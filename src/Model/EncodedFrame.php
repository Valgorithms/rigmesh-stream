<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

/**
 * Encoded video or audio frame payload. Raw media bytes are never exposed by toSafeSummaryArray().
 */
final readonly class EncodedFrame
{
    public function __construct(
        public MediaTrack $track,
        public int $frameId,
        public int $ptsUs,
        public bool $isKeyframe,
        public string $codec,
        public string $payload,
        public int $width = 0,
        public int $height = 0,
    ) {
    }

    /**
     * Redacted metadata summary safe for logs, status, and telemetry (never includes raw media bytes).
     *
     * @return array<string, mixed>
     */
    public function toSafeSummaryArray(): array
    {
        return [
            'track' => $this->track->value,
            'frame_id' => $this->frameId,
            'pts_us' => $this->ptsUs,
            'is_keyframe' => $this->isKeyframe,
            'codec' => $this->codec,
            'payload_bytes' => strlen($this->payload),
            'width' => $this->width,
            'height' => $this->height,
        ];
    }
}
