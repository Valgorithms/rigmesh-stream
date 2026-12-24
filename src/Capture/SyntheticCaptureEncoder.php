<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Capture;

use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Stream\Model\EncodedFrame;
use Valgorithms\Rigmesh\Stream\Model\MediaTrack;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;

/**
 * Deterministic offline capture/encoder emitting synthetic multi-kilobyte IDR keyframes,
 * smaller delta P-frames, and Opus audio packets. Always labeled Provenance::Simulated.
 */
final class SyntheticCaptureEncoder implements CaptureEncoderInterface
{
    private StreamProfile $profile;
    private bool $keyframeRequested = true;

    public function __construct(?StreamProfile $profile = null)
    {
        $this->profile = $profile ?? StreamProfile::presets()['720p60_wan'];
    }

    public function backendName(): string
    {
        return 'synthetic-offline';
    }

    public function provenance(): Provenance
    {
        return Provenance::Simulated;
    }

    public function supportedCodecs(): array
    {
        return ['h264', 'h265', 'av1', 'opus'];
    }

    public function configure(StreamProfile $profile): void
    {
        $this->profile = $profile;
    }

    public function requestKeyframe(): void
    {
        $this->keyframeRequested = true;
    }

    public function captureVideoFrame(int $frameId, int $ptsUs): EncodedFrame
    {
        $isIdr = $this->keyframeRequested || ($frameId % max(1, $this->profile->keyframeIntervalFrames) === 1);
        $this->keyframeRequested = false;

        $prefix = sprintf(
            '%s:%s:f=%d:%dx%d@%d:%dk:',
            $isIdr ? 'IDR' : 'PFR',
            $this->profile->videoCodec->value,
            $frameId,
            $this->profile->width,
            $this->profile->height,
            $this->profile->fps,
            $this->profile->bitrateKbps,
        );
        $targetBytes = $isIdr ? 3200 : 480;
        $filler = str_repeat($isIdr ? 'K' : 'p', max(0, $targetBytes - strlen($prefix)));

        return new EncodedFrame(
            track: MediaTrack::Video,
            frameId: $frameId,
            ptsUs: $ptsUs,
            isKeyframe: $isIdr,
            codec: $this->profile->videoCodec->value,
            payload: $prefix . $filler,
            width: $this->profile->width,
            height: $this->profile->height,
        );
    }

    public function captureAudioFrame(int $frameId, int $ptsUs): EncodedFrame
    {
        $prefix = sprintf('OPUS:f=%d:%dHz:%dch:', $frameId, $this->profile->audioSampleRateHz, $this->profile->audioChannels);
        $payload = $prefix . str_repeat('a', max(0, 160 - strlen($prefix)));

        return new EncodedFrame(
            track: MediaTrack::Audio,
            frameId: $frameId,
            ptsUs: $ptsUs,
            isKeyframe: true,
            codec: $this->profile->audioCodec->value,
            payload: $payload,
        );
    }

    public function close(): void
    {
    }
}
