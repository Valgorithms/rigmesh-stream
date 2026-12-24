<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Packet;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Stream\Model\EncodedFrame;
use Valgorithms\Rigmesh\Stream\Model\MediaTrack;

/**
 * 30-byte binary MTU-safe packet framing for video and Opus audio over UDP (RMMS v1).
 * Uses CRC-16/CCITT over fragment payload bytes to reject corrupted datagrams.
 */
final class MediaPacketCodec
{
    public const string MAGIC = 'RMMS';
    public const int VERSION = 1;
    public const int HEADER_BYTES = 30;
    public const int DEFAULT_MAX_FRAGMENT_PAYLOAD = 1170;

    private const int FLAG_KEYFRAME = 0x01;
    private const int FLAG_END_OF_FRAME = 0x02;

    /**
     * @return list<string>
     */
    public static function fragment(EncodedFrame $frame, int $maxFragmentPayloadBytes = self::DEFAULT_MAX_FRAGMENT_PAYLOAD): array
    {
        if ($maxFragmentPayloadBytes < 16) {
            throw new InvalidArgumentException('Fragment payload size must be at least 16 bytes.');
        }

        $totalLen = strlen($frame->payload);
        $fragCount = $totalLen === 0 ? 1 : (int) ceil($totalLen / $maxFragmentPayloadBytes);
        if ($fragCount > 65535) {
            throw new InvalidArgumentException('Frame requires more than 65535 fragments.');
        }

        $trackByte = $frame->track === MediaTrack::Video ? 1 : 2;
        $packets = [];
        for ($i = 0; $i < $fragCount; $i++) {
            $chunk = $totalLen === 0 ? '' : substr($frame->payload, $i * $maxFragmentPayloadBytes, $maxFragmentPayloadBytes);
            $flags = 0;
            if ($frame->isKeyframe) {
                $flags |= self::FLAG_KEYFRAME;
            }
            if ($i === $fragCount - 1) {
                $flags |= self::FLAG_END_OF_FRAME;
            }
            $crc = self::crc16Ccitt($chunk);
            $header = self::MAGIC . pack(
                'CCCCNnnJNn',
                self::VERSION,
                $trackByte,
                $flags,
                0,
                $frame->frameId & 0xFFFFFFFF,
                $i,
                $fragCount,
                $frame->ptsUs,
                strlen($chunk),
                $crc,
            );
            $packets[] = $header . $chunk;
        }

        return $packets;
    }

    /**
     * @return array{
     *   track: MediaTrack,
     *   is_keyframe: bool,
     *   end_of_frame: bool,
     *   frame_id: int,
     *   frag_index: int,
     *   frag_count: int,
     *   pts_us: int,
     *   payload: string
     * }
     */
    public static function decode(string $packet): array
    {
        if (strlen($packet) < self::HEADER_BYTES) {
            throw new RuntimeException('RMMS packet shorter than 30-byte header.');
        }
        if (substr($packet, 0, 4) !== self::MAGIC) {
            throw new RuntimeException('Invalid RMMS packet magic.');
        }

        /** @var array<string, int> $u */
        $u = unpack(
            'Cver/Ctrack/Cflags/Cres/Nframe_id/nfrag_idx/nfrag_cnt/Jpts_us/Npayload_len/ncrc16',
            substr($packet, 4, self::HEADER_BYTES - 4),
        );
        if ($u['ver'] !== self::VERSION) {
            throw new RuntimeException("Unsupported RMMS version: {$u['ver']}");
        }
        if ($u['track'] !== 1 && $u['track'] !== 2) {
            throw new RuntimeException("Invalid RMMS track byte: {$u['track']}");
        }
        if ($u['frag_cnt'] < 1 || $u['frag_idx'] >= $u['frag_cnt']) {
            throw new RuntimeException('Invalid RMMS fragment bounds.');
        }
        $payload = substr($packet, self::HEADER_BYTES);
        if (strlen($payload) !== $u['payload_len']) {
            throw new RuntimeException('RMMS payload length mismatch.');
        }
        $computedCrc = self::crc16Ccitt($payload);
        if ($computedCrc !== $u['crc16']) {
            throw new RuntimeException('RMMS CRC-16 integrity check failed.');
        }

        return [
            'track' => $u['track'] === 1 ? MediaTrack::Video : MediaTrack::Audio,
            'is_keyframe' => ($u['flags'] & self::FLAG_KEYFRAME) !== 0,
            'end_of_frame' => ($u['flags'] & self::FLAG_END_OF_FRAME) !== 0,
            'frame_id' => $u['frame_id'],
            'frag_index' => $u['frag_idx'],
            'frag_count' => $u['frag_cnt'],
            'pts_us' => $u['pts_us'],
            'payload' => $payload,
        ];
    }

    public static function crc16Ccitt(string $data): int
    {
        $crc = 0xFFFF;
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $crc ^= ord($data[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                if (($crc & 0x8000) !== 0) {
                    $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }

        return $crc & 0xFFFF;
    }
}
