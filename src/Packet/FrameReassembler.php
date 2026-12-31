<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Packet;

use Valgorithms\Rigmesh\Stream\Model\EncodedFrame;
use Valgorithms\Rigmesh\Stream\Model\MediaTrack;

/**
 * Bounded out-of-order MTU fragment reassembler with dropped-frame and IDR recovery signaling.
 */
final class FrameReassembler
{
    /** @var array<int, array{track: MediaTrack, frame_id: int, pts_us: int, is_keyframe: bool, frag_count: int, frags: array<int, string>}> */
    private array $buffers = [];

    private int $droppedVideoFrames = 0;
    private int $lastCompletedVideoFrameId = 0;
    /** @var array<int, true> Video frame IDs already counted as dropped via early eviction */
    private array $evictedVideoFrameIds = [];
    private bool $needsIdrRecovery = false;

    public function __construct(private readonly int $maxBufferedFrames = 8)
    {
    }

    public function ingest(string $packet, string $videoCodec = 'h265', string $audioCodec = 'opus'): ?EncodedFrame
    {
        $part = MediaPacketCodec::decode($packet);
        $key = ($part['frame_id'] << 2) | ($part['track'] === MediaTrack::Video ? 1 : 2);

        if (!isset($this->buffers[$key])) {
            if ($part['track'] === MediaTrack::Video && $this->lastCompletedVideoFrameId > 0 && $part['frame_id'] <= $this->lastCompletedVideoFrameId) {
                return null;
            }
            $this->buffers[$key] = [
                'track' => $part['track'],
                'frame_id' => $part['frame_id'],
                'pts_us' => $part['pts_us'],
                'is_keyframe' => $part['is_keyframe'],
                'frag_count' => $part['frag_count'],
                'frags' => [],
            ];
            $this->evictIfNeeded($part['track'], $part['frame_id']);
        }

        $this->buffers[$key]['frags'][$part['frag_index']] = $part['payload'];
        if (count($this->buffers[$key]['frags']) < $this->buffers[$key]['frag_count']) {
            return null;
        }

        $entry = $this->buffers[$key];
        unset($this->buffers[$key]);

        if ($entry['frag_count'] === 1) {
            $payload = $entry['frags'][0] ?? '';
        } else {
            ksort($entry['frags']);
            $payload = implode('', $entry['frags']);
        }

        if ($entry['track'] === MediaTrack::Video) {
            unset($this->evictedVideoFrameIds[$entry['frame_id']]);
            if ($this->lastCompletedVideoFrameId > 0 && $entry['frame_id'] > $this->lastCompletedVideoFrameId + 1) {
                // Any skipped older incomplete video frames indicate loss; signal IDR recovery without double-counting already-evicted frames.
                $this->evictOlderVideoBuffers($entry['frame_id']);
                $alreadyCounted = 0;
                foreach ($this->evictedVideoFrameIds as $evictedId => $_) {
                    if ($evictedId > $this->lastCompletedVideoFrameId && $evictedId < $entry['frame_id']) {
                        $alreadyCounted++;
                        unset($this->evictedVideoFrameIds[$evictedId]);
                    } elseif ($evictedId <= $this->lastCompletedVideoFrameId) {
                        unset($this->evictedVideoFrameIds[$evictedId]);
                    }
                }
                $gapDrops = ($entry['frame_id'] - $this->lastCompletedVideoFrameId - 1) - $alreadyCounted;
                if ($gapDrops > 0) {
                    $this->droppedVideoFrames += $gapDrops;
                }
                $this->needsIdrRecovery = true;
            }
            if ($entry['frame_id'] > $this->lastCompletedVideoFrameId) {
                $this->lastCompletedVideoFrameId = $entry['frame_id'];
                foreach ($this->evictedVideoFrameIds as $evictedId => $_) {
                    if ($evictedId <= $this->lastCompletedVideoFrameId) {
                        unset($this->evictedVideoFrameIds[$evictedId]);
                    }
                }
            }
            if ($entry['is_keyframe']) {
                $this->needsIdrRecovery = false;
            }
        }

        return new EncodedFrame(
            track: $entry['track'],
            frameId: $entry['frame_id'],
            ptsUs: $entry['pts_us'],
            isKeyframe: $entry['is_keyframe'],
            codec: $entry['track'] === MediaTrack::Video ? $videoCodec : $audioCodec,
            payload: $payload,
        );
    }

    public function droppedVideoFrames(): int
    {
        return $this->droppedVideoFrames;
    }

    public function needsIdrRecovery(): bool
    {
        return $this->needsIdrRecovery;
    }

    public function consumeIdrRecoveryFlag(): bool
    {
        $val = $this->needsIdrRecovery;
        $this->needsIdrRecovery = false;

        return $val;
    }

    private function evictIfNeeded(MediaTrack $newTrack, int $newFrameId): void
    {
        while (count($this->buffers) > $this->maxBufferedFrames) {
            $oldestKey = array_key_first($this->buffers);
            if ($oldestKey === null) {
                break;
            }
            $old = $this->buffers[$oldestKey];
            unset($this->buffers[$oldestKey]);
            if ($old['track'] === MediaTrack::Video) {
                $this->recordEvictedVideoDrop($old['frame_id']);
            }
        }
        if ($newTrack === MediaTrack::Video) {
            foreach ($this->buffers as $bufKey => $buf) {
                if ($buf['track'] === MediaTrack::Video && $buf['frame_id'] + 2 <= $newFrameId) {
                    unset($this->buffers[$bufKey]);
                    $this->recordEvictedVideoDrop($buf['frame_id']);
                }
            }
        }
    }

    private function recordEvictedVideoDrop(int $frameId): void
    {
        if (!isset($this->evictedVideoFrameIds[$frameId])) {
            $this->evictedVideoFrameIds[$frameId] = true;
            $this->droppedVideoFrames++;
        }
        $this->needsIdrRecovery = true;
    }

    private function evictOlderVideoBuffers(int $currentFrameId): void
    {
        foreach ($this->buffers as $bufKey => $buf) {
            if ($buf['track'] === MediaTrack::Video && $buf['frame_id'] < $currentFrameId) {
                unset($this->buffers[$bufKey]);
            }
        }
    }
}
