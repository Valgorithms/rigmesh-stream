# rigmesh-stream

GeForce NOW–class adaptive WAN/LAN video and Opus audio streaming layer for `rigmesh`:

- **MTU-safe encrypted UDP media framing (`RMMS` v1):** `MediaPacketCodec` splits encoded video/Opus frames into `<= 1200`-byte packets with CRC-16/CCITT integrity verification; `FrameReassembler` handles out-of-order arrival in a bounded buffer and flags `needsIdrRecovery()` on dropped fragments or skipped video frames.
- **AIMD adaptive bitrate, resolution & FPS ladder:** `AdaptiveBitrateController` steps across `1080p60` → `720p60` → `720p30` → `480p30`, requests IDR keyframes on tier changes, and never exceeds `SharePolicy::maxWanBitrateKbps`.
- **Default-closed & privacy-safe:** Enforces `CapabilityScope::StreamView`, guest application allowlists, hard bitrate caps, live revocation, and emergency stop; `EncodedFrame::toSafeSummaryArray()` never emits raw video or audio bytes.
- **Capture/encode adapter hooks:** `CaptureEncoderInterface`, deterministic `SyntheticCaptureEncoder` (`simulated`), `NativeCaptureProbe` (parses `ffmpeg` encoder/capture capabilities), and cross-OS `FfmpegCaptureEncoder::buildCommand()` (Windows `ddagrab`/`gdigrab` + NVENC/AMF/QSV/libx264; Linux `pipewire`/`x11grab` + VAAPI/NVENC/libx264).

## Provenance

Offline PHPUnit tests, synthetic frame fragmentation/reassembly, AIMD control, loopback TCP/UDP/relay transport tests, and command-builder checks are `measured` (synthetic media payloads labeled `simulated`). Live GPU capture/encoding (NVENC/AMF/QSV/VAAPI/DXGI/PipeWire), real Opus audio capture/playback, and live public-Internet WAN streaming remain `untested`.
