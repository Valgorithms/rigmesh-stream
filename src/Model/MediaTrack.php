<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

enum MediaTrack: string
{
    case Video = 'video';
    case Audio = 'audio';
}
