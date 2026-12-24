<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Capture;

use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

/**
 * Probes host capture/encode backend availability by parsing ffmpeg encoder output.
 * Always reports Provenance::Untested for live GPU capture/encode until benchmarked on real hardware.
 */
final class NativeCaptureProbe
{
    /**
     * @return array{
     *   os_env: string,
     *   ffmpeg_available: bool,
     *   video_encoders: list<string>,
     *   audio_encoders: list<string>,
     *   capture_sources: list<string>,
     *   runtime_provenance: string
     * }
     */
    public static function parseFfmpegEncoders(string $encoderOutput, OsEnvironment $osEnv, bool $ffmpegAvailable = true): array
    {
        $videoCandidates = ['hevc_nvenc', 'h264_nvenc', 'av1_nvenc', 'hevc_amf', 'h264_amf', 'hevc_qsv', 'h264_qsv', 'hevc_vaapi', 'h264_vaapi', 'libx264', 'libx265'];
        $audioCandidates = ['libopus', 'opus'];

        $videoFound = [];
        foreach ($videoCandidates as $enc) {
            if (preg_match('/\b' . preg_quote($enc, '/') . '\b/', $encoderOutput) === 1) {
                $videoFound[] = $enc;
            }
        }

        $audioFound = [];
        foreach ($audioCandidates as $enc) {
            if (preg_match('/\b' . preg_quote($enc, '/') . '\b/', $encoderOutput) === 1) {
                $audioFound[] = $enc;
            }
        }

        $captureSources = $osEnv === OsEnvironment::Windows
            ? ['ddagrab', 'gdigrab']
            : ['pipewire', 'x11grab'];

        return [
            'os_env' => $osEnv->value,
            'ffmpeg_available' => $ffmpegAvailable,
            'video_encoders' => $videoFound,
            'audio_encoders' => $audioFound,
            'capture_sources' => $ffmpegAvailable ? $captureSources : [],
            'runtime_provenance' => Provenance::Untested->value,
        ];
    }

    /**
     * @return array{
     *   os_env: string,
     *   ffmpeg_available: bool,
     *   video_encoders: list<string>,
     *   audio_encoders: list<string>,
     *   capture_sources: list<string>,
     *   runtime_provenance: string
     * }
     */
    public static function probeHost(OsEnvironment $osEnv): array
    {
        $pipes = [];
        $proc = @proc_open(
            ['ffmpeg', '-hide_banner', '-encoders'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return self::parseFfmpegEncoders('', $osEnv, false);
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return self::parseFfmpegEncoders($out . "\n" . $err, $osEnv, $code === 0);
    }

    /**
     * @return list<string>
     */
    public static function parseFfmpegFilters(string $filterOutput): array
    {
        $candidates = ['ddagrab', 'hwmap', 'scale_cuda', 'scale_d3d11', 'scale_qsv', 'scale_vaapi'];
        $found = [];
        foreach ($candidates as $filter) {
            if (preg_match('/\b' . preg_quote($filter, '/') . '\b/', $filterOutput) === 1) {
                $found[] = $filter;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    public static function probeFfmpegFilters(): array
    {
        $pipes = [];
        $proc = @proc_open(
            ['ffmpeg', '-hide_banner', '-filters'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return [];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            return [];
        }

        return self::parseFfmpegFilters($out . "\n" . $err);
    }
}
