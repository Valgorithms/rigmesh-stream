<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Policy;

use Valgorithms\Rigmesh\Stream\AdaptiveBitrateController;
use Valgorithms\Rigmesh\Stream\Capture\VirtualDisplayDetector;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;

/**
 * Enforces per-guest streaming quotas (maxFps, maxBitrateKbps, maxSessionSeconds,
 * virtualDisplayOnly) on StreamProfile / session start requests without requiring
 * unmerged rigmesh-security extensions.
 */
final class GuestStreamQuotaEnforcer
{
    /**
     * @var array<string, array{
     *   maxFps: int|null,
     *   maxBitrateKbps: int|null,
     *   maxSessionSeconds: int|null,
     *   virtualDisplayOnly: bool
     * }>
     */
    private array $guestQuotas = [];

    /**
     * @param array<string, array<string, mixed>> $guestQuotas
     */
    public function __construct(
        public readonly ?int $defaultMaxFps = null,
        public readonly ?int $defaultMaxBitrateKbps = null,
        public readonly ?int $defaultMaxSessionSeconds = null,
        public readonly bool $defaultVirtualDisplayOnly = false,
        array $guestQuotas = [],
    ) {
        foreach ($guestQuotas as $peerId => $quota) {
            $this->setGuestQuota((string) $peerId, $quota);
        }
    }

    /**
     * @param array<string, mixed> $quota
     */
    public function setGuestQuota(string $peerId, array $quota): void
    {
        $this->guestQuotas[$peerId] = $this->normalizeQuota($quota);
    }

    public function removeGuestQuota(string $peerId): void
    {
        unset($this->guestQuotas[$peerId]);
    }

    /**
     * @param array<string, mixed>|null $quotaOverride
     * @return array{
     *   maxFps: int|null,
     *   maxBitrateKbps: int|null,
     *   maxSessionSeconds: int|null,
     *   virtualDisplayOnly: bool
     * }
     */
    public function quotaFor(string $peerId, ?array $quotaOverride = null): array
    {
        if ($quotaOverride !== null) {
            return $this->normalizeQuota($quotaOverride);
        }

        if (isset($this->guestQuotas[$peerId])) {
            return $this->guestQuotas[$peerId];
        }

        return [
            'maxFps' => $this->defaultMaxFps,
            'maxBitrateKbps' => $this->defaultMaxBitrateKbps,
            'maxSessionSeconds' => $this->defaultMaxSessionSeconds,
            'virtualDisplayOnly' => $this->defaultVirtualDisplayOnly,
        ];
    }

    /**
     * @param array{
     *   session_elapsed_seconds?: int,
     *   requested_duration_seconds?: int,
     *   is_virtual_display?: bool|null,
     *   displays?: array<int|string, mixed>,
     *   requested_display_index?: int|null
     * } $context
     * @param array<string, mixed>|null $quotaOverride
     * @return array{
     *   allowed: bool,
     *   action: 'allow'|'clamp'|'deny',
     *   reasons: list<string>,
     *   profile: StreamProfile,
     *   effective_max_fps: int|null,
     *   effective_max_bitrate_kbps: int|null,
     *   effective_max_session_seconds: int|null,
     *   virtual_display_only: bool
     * }
     */
    public function evaluate(
        string $peerId,
        StreamProfile $requestedProfile,
        array $context = [],
        ?array $quotaOverride = null,
    ): array {
        $quota = $this->quotaFor($peerId, $quotaOverride);
        $allowed = true;
        $clamped = false;
        $reasons = [];
        $profile = $requestedProfile;

        if ($quota['virtualDisplayOnly']) {
            if (array_key_exists('displays', $context) && is_array($context['displays'])) {
                $reqIdx = isset($context['requested_display_index']) && is_int($context['requested_display_index'])
                    ? $context['requested_display_index']
                    : null;
                $selection = VirtualDisplayDetector::selectDisplay($context['displays'], $reqIdx, true);
                if (!$selection['ok']) {
                    $allowed = false;
                    $reasons[] = $selection['reason'];
                }
            } elseif (($context['is_virtual_display'] ?? null) !== true) {
                $allowed = false;
                $reasons[] = ($context['is_virtual_display'] ?? null) === false
                    ? 'Guest quota requires a virtual/IDD display, but a physical display was selected.'
                    : 'Guest quota requires a virtual/IDD display, but no verified virtual display was provided.';
            }
        }

        $maxSessionSeconds = $quota['maxSessionSeconds'];
        if ($maxSessionSeconds !== null) {
            if ($maxSessionSeconds <= 0) {
                $allowed = false;
                $reasons[] = "Guest max session duration quota ({$maxSessionSeconds}s) does not permit streaming.";
            } elseif (isset($context['session_elapsed_seconds']) && (int) $context['session_elapsed_seconds'] >= $maxSessionSeconds) {
                $elapsed = (int) $context['session_elapsed_seconds'];
                $allowed = false;
                $reasons[] = "Guest session TTL exceeded ({$elapsed}s >= {$maxSessionSeconds}s limit).";
            } elseif (isset($context['requested_duration_seconds']) && (int) $context['requested_duration_seconds'] > $maxSessionSeconds) {
                $reqDuration = (int) $context['requested_duration_seconds'];
                $allowed = false;
                $reasons[] = "Requested session duration ({$reqDuration}s) exceeds guest quota ({$maxSessionSeconds}s).";
            }
        }

        $maxBitrateKbps = $quota['maxBitrateKbps'];
        if ($maxBitrateKbps !== null) {
            if ($maxBitrateKbps < AdaptiveBitrateController::MIN_BITRATE_KBPS) {
                $allowed = false;
                $reasons[] = "Guest max bitrate quota ({$maxBitrateKbps} kbps) is below minimum stream bitrate (" . AdaptiveBitrateController::MIN_BITRATE_KBPS . ' kbps).';
            } elseif ($profile->bitrateKbps > $maxBitrateKbps) {
                $oldBitrate = $profile->bitrateKbps;
                $profile = $profile->withBitrateKbps($maxBitrateKbps);
                $clamped = true;
                $reasons[] = "Clamped bitrate from {$oldBitrate} kbps to guest quota {$maxBitrateKbps} kbps.";
            }
        }

        $maxFps = $quota['maxFps'];
        if ($maxFps !== null) {
            if ($maxFps <= 0) {
                $allowed = false;
                $reasons[] = "Guest max FPS quota ({$maxFps}) does not permit streaming.";
            } elseif ($profile->fps > $maxFps) {
                $oldFps = $profile->fps;
                $profile = new StreamProfile(
                    width: $profile->width,
                    height: $profile->height,
                    fps: $maxFps,
                    bitrateKbps: $profile->bitrateKbps,
                    videoCodec: $profile->videoCodec,
                    audioCodec: $profile->audioCodec,
                    audioBitrateKbps: $profile->audioBitrateKbps,
                    audioChannels: $profile->audioChannels,
                    audioSampleRateHz: $profile->audioSampleRateHz,
                    keyframeIntervalFrames: $profile->keyframeIntervalFrames,
                    maxPacketBytes: $profile->maxPacketBytes,
                );
                $clamped = true;
                $reasons[] = "Clamped FPS from {$oldFps} to guest quota {$maxFps}.";
            }
        }

        if (!$allowed) {
            return [
                'allowed' => false,
                'action' => 'deny',
                'reasons' => $reasons,
                'profile' => $requestedProfile,
                'effective_max_fps' => $maxFps,
                'effective_max_bitrate_kbps' => $maxBitrateKbps,
                'effective_max_session_seconds' => $maxSessionSeconds,
                'virtual_display_only' => $quota['virtualDisplayOnly'],
            ];
        }

        return [
            'allowed' => true,
            'action' => $clamped ? 'clamp' : 'allow',
            'reasons' => $reasons,
            'profile' => $profile,
            'effective_max_fps' => $maxFps,
            'effective_max_bitrate_kbps' => $maxBitrateKbps,
            'effective_max_session_seconds' => $maxSessionSeconds,
            'virtual_display_only' => $quota['virtualDisplayOnly'],
        ];
    }

    public function isSessionExpired(string $peerId, int $startedAtUnix, ?int $nowUnix = null): bool
    {
        $maxSessionSeconds = $this->quotaFor($peerId)['maxSessionSeconds'];
        if ($maxSessionSeconds === null) {
            return false;
        }
        if ($maxSessionSeconds <= 0) {
            return true;
        }

        $now = $nowUnix ?? time();

        return ($now - $startedAtUnix) >= $maxSessionSeconds;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{
     *   maxFps: int|null,
     *   maxBitrateKbps: int|null,
     *   maxSessionSeconds: int|null,
     *   virtualDisplayOnly: bool
     * }
     */
    private function normalizeQuota(array $raw): array
    {
        $maxFps = array_key_exists('maxFps', $raw)
            ? $raw['maxFps']
            : (array_key_exists('max_fps', $raw) ? $raw['max_fps'] : $this->defaultMaxFps);
        $maxBitrate = array_key_exists('maxBitrateKbps', $raw)
            ? $raw['maxBitrateKbps']
            : (array_key_exists('max_bitrate_kbps', $raw) ? $raw['max_bitrate_kbps'] : $this->defaultMaxBitrateKbps);
        $maxSession = array_key_exists('maxSessionSeconds', $raw)
            ? $raw['maxSessionSeconds']
            : (array_key_exists('max_session_seconds', $raw) ? $raw['max_session_seconds'] : $this->defaultMaxSessionSeconds);
        $virtualOnly = array_key_exists('virtualDisplayOnly', $raw)
            ? $raw['virtualDisplayOnly']
            : (array_key_exists('virtual_display_only', $raw) ? $raw['virtual_display_only'] : $this->defaultVirtualDisplayOnly);

        return [
            'maxFps' => $maxFps === null ? null : (int) $maxFps,
            'maxBitrateKbps' => $maxBitrate === null ? null : (int) $maxBitrate,
            'maxSessionSeconds' => $maxSession === null ? null : (int) $maxSession,
            'virtualDisplayOnly' => (bool) $virtualOnly,
        ];
    }
}
