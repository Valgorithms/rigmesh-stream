<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream;

use React\Promise\PromiseInterface;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Stream\Model\EncodedFrame;
use Valgorithms\Rigmesh\Stream\Model\MediaTrack;
use Valgorithms\Rigmesh\Stream\Model\ReceiverFeedback;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;
use Valgorithms\Rigmesh\Stream\Model\StreamSessionDescriptor;
use Valgorithms\Rigmesh\Stream\Packet\FrameReassembler;
use Valgorithms\Rigmesh\Transport\TransportInterface;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;

/**
 * Transport-agnostic streaming client supporting LAN TCP, WAN direct UDP (with automatic
 * RMMS fragment reassembly & IDR recovery flagging), and WAN blind relay transports.
 */
final class StreamClient
{
    private readonly FrameReassembler $reassembler;

    /** @var (callable(EncodedFrame): void)|null */
    private $frameListener = null;

    /** @var (callable(): void)|null */
    private $idrNeededListener = null;

    private string $videoCodec = 'h265';
    private string $audioCodec = 'opus';

    public function __construct(
        private readonly TransportInterface $transport,
        ?FrameReassembler $reassembler = null,
    ) {
        $this->reassembler = $reassembler ?? new FrameReassembler();

        if ($this->transport instanceof UdpTransportClient) {
            $this->transport->onDatagram(function (string $datagram): void {
                try {
                    $frame = $this->reassembler->ingest($datagram, $this->videoCodec, $this->audioCodec);
                } catch (Throwable) {
                    return;
                }
                if ($this->idrNeededListener !== null && $this->reassembler->needsIdrRecovery()) {
                    ($this->idrNeededListener)();
                }
                if ($frame !== null && $this->frameListener !== null) {
                    ($this->frameListener)($frame);
                }
            });
        }
    }

    /**
     * @param callable(EncodedFrame): void $listener
     */
    public function onFrame(callable $listener): void
    {
        $this->frameListener = $listener;
    }

    /**
     * @param callable(): void $listener
     */
    public function onIdrNeeded(callable $listener): void
    {
        $this->idrNeededListener = $listener;
    }

    public function reassembler(): FrameReassembler
    {
        return $this->reassembler;
    }

    public function needsIdrRecovery(): bool
    {
        return $this->reassembler->needsIdrRecovery();
    }

    /**
     * @return PromiseInterface<StreamSessionDescriptor>
     */
    public function openSession(
        string $applicationId,
        ?StreamProfile $requestedProfile = null,
        ?bool $preferSkipCrc = null,
        ?int $maxFragmentPayload = null,
        ?bool $drawMouse = null,
    ): PromiseInterface {
        $header = [
            'op' => 'stream_open',
            'application_id' => $applicationId,
        ];
        if ($requestedProfile !== null) {
            $header['profile'] = $requestedProfile->toArray();
        }
        $useSkipCrc = $preferSkipCrc ?? ($this->transport instanceof UdpTransportClient);
        if ($useSkipCrc) {
            $header['rmms_skip_crc'] = true;
        }
        if ($maxFragmentPayload !== null) {
            $header['max_fragment_payload'] = max(512, min(1400, $maxFragmentPayload));
        }
        if ($drawMouse !== null) {
            $header['draw_mouse'] = $drawMouse;
        }

        return $this->transport->sendFrame(new Frame($header))->then(function (Frame $reply): StreamSessionDescriptor {
            /** @var array<string, mixed> $sess */
            $sess = is_array($reply->header['session'] ?? null) ? $reply->header['session'] : [];
            $desc = StreamSessionDescriptor::fromArray($sess);
            $this->videoCodec = $desc->profile->videoCodec->value;
            $this->audioCodec = $desc->profile->audioCodec->value;

            return $desc;
        });
    }

    /**
     * @return PromiseInterface<EncodedFrame>
     */
    public function pullFrame(string $sessionId, MediaTrack $track = MediaTrack::Video): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'stream_pull_frame',
            'session_id' => $sessionId,
            'track' => $track->value,
        ]))->then(static function (Frame $reply) use ($track): EncodedFrame {
            /** @var array<string, mixed> $meta */
            $meta = is_array($reply->header['frame'] ?? null) ? $reply->header['frame'] : [];

            return new EncodedFrame(
                track: MediaTrack::tryFrom((string) ($meta['track'] ?? $track->value)) ?? $track,
                frameId: (int) ($meta['frame_id'] ?? 0),
                ptsUs: (int) ($meta['pts_us'] ?? 0),
                isKeyframe: (bool) ($meta['is_keyframe'] ?? false),
                codec: (string) ($meta['codec'] ?? ''),
                payload: $reply->payload,
                width: (int) ($meta['width'] ?? 0),
                height: (int) ($meta['height'] ?? 0),
            );
        });
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function sendFeedback(ReceiverFeedback $feedback): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'stream_feedback',
            'feedback' => $feedback->toArray(),
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function requestIdr(string $sessionId): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'stream_request_idr',
            'session_id' => $sessionId,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function closeSession(string $sessionId): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame([
            'op' => 'stream_close',
            'session_id' => $sessionId,
        ]))->then(static fn (Frame $r): array => $r->header);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function status(): PromiseInterface
    {
        return $this->transport->sendFrame(new Frame(['op' => 'stream_status']))
            ->then(static fn (Frame $r): array => $r->header);
    }
}
