<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream;

use Valgorithms\Rigmesh\Stream\Model\ReceiverFeedback;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;

/**
 * AIMD adaptive bitrate, resolution, and FPS ladder controller strictly bounded
 * by host SharePolicy::maxWanBitrateKbps and session hard cap.
 */
final class AdaptiveBitrateController
{
    public const int MIN_BITRATE_KBPS = 1_000;

    /** @var list<array{width: int, height: int, fps: int, min_kbps: int}> highest to lowest */
    private const array TIER_LADDER = [
        ['width' => 1920, 'height' => 1080, 'fps' => 60, 'min_kbps' => 10_000],
        ['width' => 1280, 'height' => 720, 'fps' => 60, 'min_kbps' => 5_500],
        ['width' => 1280, 'height' => 720, 'fps' => 30, 'min_kbps' => 3_000],
        ['width' => 854, 'height' => 480, 'fps' => 30, 'min_kbps' => 1_000],
    ];

    /** @var array<string, int> sessionId => consecutive healthy sample count */
    private array $healthyStreak = [];

    /**
     * @return array{profile: StreamProfile, request_idr: bool, action: string}
     */
    public function evaluate(StreamProfile $current, ReceiverFeedback $feedback, int $hardCapKbps): array
    {
        $cap = max(self::MIN_BITRATE_KBPS, $hardCapKbps);
        $baseBitrate = min($current->bitrateKbps, $cap);
        $requestIdr = $feedback->requestIdr;

        if ($feedback->packetLossPercent >= 5.0 || $feedback->rttMs >= 120.0) {
            $this->healthyStreak[$feedback->sessionId] = 0;
            $nextBitrate = max(self::MIN_BITRATE_KBPS, (int) round($baseBitrate * 0.65));
            $tier = $this->selectTierForBitrate($nextBitrate, $current);
            $changedTier = $tier['width'] !== $current->width || $tier['height'] !== $current->height || $tier['fps'] !== $current->fps;

            return [
                'profile' => $current->withTier($tier['width'], $tier['height'], $tier['fps'], $nextBitrate),
                'request_idr' => $requestIdr || $changedTier,
                'action' => $changedTier ? 'severe_drop_tier_down' : 'severe_drop_bitrate',
            ];
        }

        if ($feedback->packetLossPercent >= 1.5 || $feedback->rttMs >= 70.0 || $feedback->jitterMs >= 15.0) {
            $this->healthyStreak[$feedback->sessionId] = 0;
            $nextBitrate = max(self::MIN_BITRATE_KBPS, (int) round($baseBitrate * 0.85));

            return [
                'profile' => $current->withBitrateKbps($nextBitrate),
                'request_idr' => $requestIdr,
                'action' => 'moderate_drop_bitrate',
            ];
        }

        if ($feedback->packetLossPercent < 0.5 && $feedback->rttMs < 45.0 && $feedback->jitterMs < 8.0) {
            $streak = ($this->healthyStreak[$feedback->sessionId] ?? 0) + 1;
            $this->healthyStreak[$feedback->sessionId] = $streak;

            if ($streak >= 2) {
                $nextBitrate = min($cap, (int) round($baseBitrate * 1.10));
                $tier = $this->selectTierForBitrate($nextBitrate, $current, allowUpgrade: true);
                $changedTier = $tier['width'] !== $current->width || $tier['height'] !== $current->height || $tier['fps'] !== $current->fps;

                return [
                    'profile' => $current->withTier($tier['width'], $tier['height'], $tier['fps'], $nextBitrate),
                    'request_idr' => $requestIdr || $changedTier,
                    'action' => $changedTier ? 'healthy_step_up_tier' : 'healthy_increase_bitrate',
                ];
            }

            return [
                'profile' => $current->withBitrateKbps($baseBitrate),
                'request_idr' => $requestIdr,
                'action' => 'healthy_probe',
            ];
        }

        $this->healthyStreak[$feedback->sessionId] = 0;

        return [
            'profile' => $current->withBitrateKbps($baseBitrate),
            'request_idr' => $requestIdr,
            'action' => 'hold',
        ];
    }

    /**
     * @return array{width: int, height: int, fps: int, min_kbps: int}
     */
    private function selectTierForBitrate(int $bitrateKbps, StreamProfile $current, bool $allowUpgrade = false): array
    {
        $best = self::TIER_LADDER[count(self::TIER_LADDER) - 1];
        foreach (self::TIER_LADDER as $tier) {
            if ($bitrateKbps >= $tier['min_kbps']) {
                $best = $tier;
                break;
            }
        }

        if (!$allowUpgrade) {
            $currentPixels = $current->width * $current->height * $current->fps;
            $bestPixels = $best['width'] * $best['height'] * $best['fps'];
            if ($bestPixels > $currentPixels) {
                return [
                    'width' => $current->width,
                    'height' => $current->height,
                    'fps' => $current->fps,
                    'min_kbps' => $bitrateKbps,
                ];
            }
        }

        return $best;
    }
}
