<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

final readonly class StreamProfile
{
    public function __construct(
        public int $width,
        public int $height,
        public int $fps,
        public int $bitrateKbps,
        public VideoCodec $videoCodec = VideoCodec::H265,
        public AudioCodec $audioCodec = AudioCodec::Opus,
        public int $audioBitrateKbps = 128,
        public int $audioChannels = 2,
        public int $audioSampleRateHz = 48_000,
        public int $keyframeIntervalFrames = 120,
        public int $maxPacketBytes = 1200,
    ) {
    }

    /**
     * @return array<string, self>
     */
    public static function presets(): array
    {
        return [
            '1080p60_high' => new self(1920, 1080, 60, 25_000, VideoCodec::H265, AudioCodec::Opus, 160),
            '1080p60_balanced' => new self(1920, 1080, 60, 15_000, VideoCodec::H265, AudioCodec::Opus, 128),
            '720p60_wan' => new self(1280, 720, 60, 8_000, VideoCodec::H265, AudioCodec::Opus, 128),
            '720p30_fallback' => new self(1280, 720, 30, 4_500, VideoCodec::H264, AudioCodec::Opus, 96),
            '480p30_constrained' => new self(854, 480, 30, 2_000, VideoCodec::H264, AudioCodec::Opus, 64),
        ];
    }

    public function withBitrateKbps(int $bitrateKbps): self
    {
        return new self(
            width: $this->width,
            height: $this->height,
            fps: $this->fps,
            bitrateKbps: max(1_000, $bitrateKbps),
            videoCodec: $this->videoCodec,
            audioCodec: $this->audioCodec,
            audioBitrateKbps: $this->audioBitrateKbps,
            audioChannels: $this->audioChannels,
            audioSampleRateHz: $this->audioSampleRateHz,
            keyframeIntervalFrames: $this->keyframeIntervalFrames,
            maxPacketBytes: $this->maxPacketBytes,
        );
    }

    public function withTier(int $width, int $height, int $fps, int $bitrateKbps): self
    {
        return new self(
            width: $width,
            height: $height,
            fps: $fps,
            bitrateKbps: max(1_000, $bitrateKbps),
            videoCodec: $this->videoCodec,
            audioCodec: $this->audioCodec,
            audioBitrateKbps: $this->audioBitrateKbps,
            audioChannels: $this->audioChannels,
            audioSampleRateHz: $this->audioSampleRateHz,
            keyframeIntervalFrames: $this->keyframeIntervalFrames,
            maxPacketBytes: $this->maxPacketBytes,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'width' => $this->width,
            'height' => $this->height,
            'fps' => $this->fps,
            'bitrate_kbps' => $this->bitrateKbps,
            'video_codec' => $this->videoCodec->value,
            'audio_codec' => $this->audioCodec->value,
            'audio_bitrate_kbps' => $this->audioBitrateKbps,
            'audio_channels' => $this->audioChannels,
            'audio_sample_rate_hz' => $this->audioSampleRateHz,
            'keyframe_interval_frames' => $this->keyframeIntervalFrames,
            'max_packet_bytes' => $this->maxPacketBytes,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            width: max(160, (int) ($data['width'] ?? 1280)),
            height: max(120, (int) ($data['height'] ?? 720)),
            fps: max(15, min(240, (int) ($data['fps'] ?? 60))),
            bitrateKbps: max(1_000, (int) ($data['bitrate_kbps'] ?? 8_000)),
            videoCodec: VideoCodec::tryFrom((string) ($data['video_codec'] ?? 'h265')) ?? VideoCodec::H265,
            audioCodec: AudioCodec::tryFrom((string) ($data['audio_codec'] ?? 'opus')) ?? AudioCodec::Opus,
            audioBitrateKbps: max(32, (int) ($data['audio_bitrate_kbps'] ?? 128)),
            audioChannels: max(1, min(8, (int) ($data['audio_channels'] ?? 2))),
            audioSampleRateHz: max(16_000, (int) ($data['audio_sample_rate_hz'] ?? 48_000)),
            keyframeIntervalFrames: max(1, (int) ($data['keyframe_interval_frames'] ?? 120)),
            maxPacketBytes: max(256, min(1400, (int) ($data['max_packet_bytes'] ?? 1200))),
        );
    }
}
