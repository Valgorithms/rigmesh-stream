<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

enum AudioCodec: string
{
    case Opus = 'opus';
    case Pcm16 = 'pcm16';
}
