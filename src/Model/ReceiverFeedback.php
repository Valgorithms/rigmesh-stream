<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

final readonly class ReceiverFeedback
{
    public function __construct(
        public string $sessionId,
        public int $lastReceivedFrameId,
        public float $rttMs,
        public float $jitterMs,
        public float $packetLossPercent,
        public float $estimatedReceiveMbps,
        public bool $requestIdr = false,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'last_received_frame_id' => $this->lastReceivedFrameId,
            'rtt_ms' => $this->rttMs,
            'jitter_ms' => $this->jitterMs,
            'packet_loss_percent' => $this->packetLossPercent,
            'estimated_receive_mbps' => $this->estimatedReceiveMbps,
            'request_idr' => $this->requestIdr,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            sessionId: (string) ($data['session_id'] ?? ''),
            lastReceivedFrameId: (int) ($data['last_received_frame_id'] ?? 0),
            rttMs: (float) ($data['rtt_ms'] ?? 0.0),
            jitterMs: (float) ($data['jitter_ms'] ?? 0.0),
            packetLossPercent: (float) ($data['packet_loss_percent'] ?? 0.0),
            estimatedReceiveMbps: (float) ($data['estimated_receive_mbps'] ?? 0.0),
            requestIdr: (bool) ($data['request_idr'] ?? false),
        );
    }
}
