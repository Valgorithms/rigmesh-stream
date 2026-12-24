<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Capture;

use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;

/**
 * Cross-OS ffmpeg low-latency screen capture/encode command builder.
 * Returns argument lists suitable for proc_open(..., ['bypass_shell' => true]) — never invokes a shell.
 */
final class FfmpegCaptureEncoder
{
    /**
     * @return list<string>
     */
    public static function buildCommand(
        StreamProfile $profile,
        OsEnvironment $osEnv,
        string $encoder = 'libx264',
        ?string $captureSource = null,
    ): array {
        $source = $captureSource ?? ($osEnv === OsEnvironment::Windows ? 'ddagrab' : 'x11grab');
        $size = "{$profile->width}x{$profile->height}";
        $fps = (string) $profile->fps;
        $bitrate = "{$profile->bitrateKbps}k";
        $gop = (string) max(1, $profile->keyframeIntervalFrames);

        $cmd = ['ffmpeg', '-hide_banner', '-loglevel', 'warning'];

        if ($osEnv === OsEnvironment::Windows) {
            if ($source === 'ddagrab') {
                $cmd = [...$cmd, '-filter_complex', "ddagrab=framerate={$fps},hwdownload,format=bgra"];
            } else {
                $cmd = [...$cmd, '-f', 'gdigrab', '-framerate', $fps, '-video_size', $size, '-i', 'desktop'];
            }
        } else {
            if ($source === 'pipewire') {
                $cmd = [...$cmd, '-f', 'pipewire', '-framerate', $fps, '-i', '0'];
            } else {
                $cmd = [...$cmd, '-f', 'x11grab', '-framerate', $fps, '-video_size', $size, '-i', ':0.0'];
            }
        }

        $cmd = [...$cmd, '-c:v', $encoder, '-b:v', $bitrate, '-maxrate', $bitrate, '-bufsize', "{$profile->bitrateKbps}k", '-g', $gop];

        if (str_contains($encoder, 'nvenc')) {
            $cmd = [...$cmd, '-preset', 'p1', '-tune', 'ull', '-zerolatency', '1'];
        } elseif (str_contains($encoder, 'amf')) {
            $cmd = [...$cmd, '-usage', 'ultralowlatency'];
        } elseif (str_contains($encoder, 'qsv')) {
            $cmd = [...$cmd, '-preset', 'veryfast', '-async_depth', '1'];
        } elseif (str_contains($encoder, 'vaapi')) {
            $cmd = [...$cmd, '-rc_mode', 'CBR'];
        } else {
            $cmd = [...$cmd, '-preset', 'ultrafast', '-tune', 'zerolatency'];
        }

        $format = $profile->videoCodec->value === 'h265' ? 'hevc' : ($profile->videoCodec->value === 'av1' ? 'ivf' : 'h264');

        return [...$cmd, '-f', $format, 'pipe:1'];
    }
}
