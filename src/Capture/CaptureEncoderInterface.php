<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Capture;

use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Stream\Model\EncodedFrame;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;

interface CaptureEncoderInterface
{
    public function backendName(): string;

    public function provenance(): Provenance;

    /**
     * @return list<string>
     */
    public function supportedCodecs(): array;

    public function configure(StreamProfile $profile): void;

    public function requestKeyframe(): void;

    public function captureVideoFrame(int $frameId, int $ptsUs): EncodedFrame;

    public function captureAudioFrame(int $frameId, int $ptsUs): EncodedFrame;

    public function close(): void;
}
