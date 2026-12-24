<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

enum VideoCodec: string
{
    case H264 = 'h264';
    case H265 = 'h265';
    case Av1 = 'av1';
}
