#include "stream_host_protocol.h"

#include <cmath>
#include <cstdlib>
#include <iostream>
#include <vector>

using namespace rigmesh::stream_host;

namespace {

void require(bool cond, const char* msg) {
    if (!cond) {
        std::cerr << "FAIL: " << msg << "\n";
        std::exit(1);
    }
}

} // namespace

int main() {
    // 1. RMH1 encode/decode round-trip
    Rmh1Header h{kKindVideo, kFlagKeyframe, kMetaCodecH264, 987654u, 424242u};
    auto raw = encodeRmh1Header(h);
    Rmh1Header out{};
    require(decodeRmh1Header(raw.data(), raw.size(), out), "valid RMH1 header should decode");
    require(out.kind == kKindVideo && out.flags == kFlagKeyframe && out.meta == kMetaCodecH264, "header fields mismatch");
    require(out.payloadLen == 987654u && out.ptsMs == 424242u, "header len/pts mismatch");

    // 2. Reject invalid magic, unknown kind, and oversized length
    auto badMagic = raw;
    badMagic[0] = 'X';
    require(!decodeRmh1Header(badMagic.data(), badMagic.size(), out), "bad magic rejected");
    auto badKind = raw;
    badKind[4] = 9;
    require(!decodeRmh1Header(badKind.data(), badKind.size(), out), "bad kind rejected");
    auto badLen = raw;
    badLen[8] = 0x02; // 32 MiB > 16 MiB
    require(!decodeRmh1Header(badLen.data(), badLen.size(), out), "oversized payload rejected");

    // 3. Stdin control parser
    require(parseControlCommand("IDR\r\n").type == ControlCmdType::Idr, "IDR parse");
    require(parseControlCommand("QUIT\n").type == ControlCmdType::Quit, "QUIT parse");
    auto br = parseControlCommand("BITRATE 15000\n");
    require(br.type == ControlCmdType::Bitrate && br.value == 15000, "BITRATE parse");
    require(parseControlCommand("BITRATE 100").value == 500, "BITRATE low clamp");
    require(parseControlCommand("BITRATE 999999").value == 50000, "BITRATE high clamp");
    require(parseControlCommand("BITRATE abc").type == ControlCmdType::Invalid, "BITRATE invalid");
    require(parseControlCommand("DRAW_MOUSE 0").type == ControlCmdType::DrawMouse && parseControlCommand("DRAW_MOUSE 0").value == 0, "DRAW_MOUSE 0");
    require(parseControlCommand("DRAW_MOUSE 1").value == 1, "DRAW_MOUSE 1");
    require(parseControlCommand("AUDIO 0").type == ControlCmdType::Audio && parseControlCommand("AUDIO 0").value == 0, "AUDIO 0");
    require(parseControlCommand("AUDIO 1").value == 1, "AUDIO 1");
    require(parseControlCommand("BOGUS").type == ControlCmdType::Invalid, "BOGUS invalid");

    // 4. Annex-B SPS/PPS cache and keyframe prepend
    std::vector<uint8_t> cachedSps;
    std::vector<uint8_t> cachedPps;
    bool isKey = false;
    const std::vector<uint8_t> spsPps = {
        0, 0, 0, 1, 0x67, 0x42, 0xE0, 0x1F,
        0, 0, 0, 1, 0x68, 0xCE, 0x3C, 0x80,
    };
    auto norm1 = cacheSpsPpsAndNormalizeKeyframe(spsPps.data(), spsPps.size(), cachedSps, cachedPps, isKey);
    require(!isKey && norm1.size() == spsPps.size(), "SPS/PPS packet not keyframe");
    require(cachedSps.size() == 8 && cachedPps.size() == 8, "SPS/PPS cached");

    const std::vector<uint8_t> bareIdr = {0, 0, 0, 1, 0x65, 0x88, 0x84, 0x01};
    auto norm2 = cacheSpsPpsAndNormalizeKeyframe(bareIdr.data(), bareIdr.size(), cachedSps, cachedPps, isKey);
    require(isKey && norm2.size() == cachedSps.size() + cachedPps.size() + bareIdr.size(), "SPS+PPS prepended to bare IDR");
    require(norm2[4] == 0x67 && norm2[12] == 0x68 && norm2[20] == 0x65, "normalized NAL order");

    const std::vector<uint8_t> pFrame = {0, 0, 0, 1, 0x41, 0x9A, 0x24};
    auto norm3 = cacheSpsPpsAndNormalizeKeyframe(pFrame.data(), pFrame.size(), cachedSps, cachedPps, isKey);
    require(!isKey && norm3.size() == pFrame.size(), "P-frame unchanged");

    // 5. IMA-ADPCM stereo round-trip SNR > 30 dB on 1 kHz / 440 Hz sine wave
    constexpr size_t kBlocks = 10;
    constexpr size_t kTotal = kBlocks * kAudioBlockSamples;
    std::vector<int16_t> orig(kTotal * 2);
    for (size_t i = 0; i < kTotal; ++i) {
        double t = static_cast<double>(i) / static_cast<double>(kAudioSampleRate);
        orig[i * 2] = static_cast<int16_t>(std::sin(2.0 * 3.141592653589793 * 1000.0 * t) * 20000.0);
        orig[i * 2 + 1] = static_cast<int16_t>(std::sin(2.0 * 3.141592653589793 * 440.0 * t) * 20000.0);
    }
    ImaAdpcmStereoEncoder enc;
    std::vector<int16_t> recon;
    recon.reserve(orig.size());
    for (size_t b = 0; b < kBlocks; ++b) {
        auto blk = enc.encodeBlock(orig.data() + b * kAudioBlockSamples * 2, kAudioBlockSamples);
        require(blk.size() == 488, "480 stereo samples encode to 488 bytes");
        std::vector<int16_t> dec;
        require(ImaAdpcmStereoDecoder::decodeBlock(blk.data(), blk.size(), dec), "block decode");
        recon.insert(recon.end(), dec.begin(), dec.end());
    }
    double sigPow = 0.0;
    double errPow = 0.0;
    for (size_t i = 0; i < orig.size(); ++i) {
        double s = static_cast<double>(orig[i]);
        double e = s - static_cast<double>(recon[i]);
        sigPow += s * s;
        errPow += e * e;
    }
    double snrDb = 10.0 * std::log10(sigPow / std::max(1.0, errPow));
    std::cout << "IMA_ADPCM_SNR_DB=" << snrDb << "\n";
    require(snrDb > 30.0, "IMA-ADPCM stereo SNR must exceed 30 dB");

    // 6. Display index bounds-checked parser
    int idx = -1;
    require(parseDisplayIndexArg("0", idx) && idx == 0, "display index 0");
    require(parseDisplayIndexArg("2", idx) && idx == 2, "display index 2");
    require(parseDisplayIndexArg("42", idx) && idx == 42, "display index 42");
    require(!parseDisplayIndexArg("", idx), "empty display index rejected");
    require(!parseDisplayIndexArg("-1", idx), "negative display index rejected");
    require(!parseDisplayIndexArg("+1", idx), "plus-signed display index rejected");
    require(!parseDisplayIndexArg(" 1", idx), "leading-space display index rejected");
    require(!parseDisplayIndexArg("1x", idx), "trailing-char display index rejected");
    require(!parseDisplayIndexArg("abc", idx), "non-numeric display index rejected");
    require(!parseDisplayIndexArg("99999999999999", idx), "overflow display index rejected");

    // 7. Virtual/IDD display name detection
    require(isVirtualDisplayName("Microsoft Indirect Display"), "Indirect Display detected");
    require(isVirtualDisplayName("IddSampleDriver"), "IddSampleDriver detected");
    require(isVirtualDisplayName("Idd_Sample_Driver"), "Idd_Sample_Driver detected");
    require(isVirtualDisplayName("Parsec Virtual Display Adapter"), "Parsec Virtual detected");
    require(isVirtualDisplayName("Sunshine Virtual Monitor"), "Sunshine Virtual detected");
    require(isVirtualDisplayName("vkms"), "vkms detected");
    require(isVirtualDisplayName("xf86-video-dummy"), "dummy detected");
    require(isVirtualDisplayName("card0-Virtual-1"), "Virtual-1 detected");
    require(isVirtualDisplayName("VIRTUAL1"), "VIRTUAL1 detected");
    require(isVirtualDisplayName("USBMMIDD"), "USBMMIDD detected");
    require(isVirtualDisplayName("MttVDD"), "MttVDD detected");
    require(!isVirtualDisplayName(""), "empty name not virtual");
    require(!isVirtualDisplayName("NVIDIA GeForce RTX 4090"), "physical NVIDIA not virtual");
    require(!isVirtualDisplayName("AMD Radeon RX 7900 XTX"), "physical AMD not virtual");
    require(!isVirtualDisplayName("Microsoft Basic Render Driver"), "basic render driver not virtual");
    require(!isVirtualDisplayName("Hidden Display"), "hidden not matched as idd");
    require(!isVirtualDisplayName("Middle Screen"), "middle not matched as idd");
    require(!isVirtualDisplayName("DP-1"), "DP-1 not virtual");
    require(!isVirtualDisplayName("HDMI-A-1"), "HDMI-A-1 not virtual");

    // 8. Media Foundation H.264 VBV rate-control caps (mean, 1.25x max, ~250ms byte buffer >= 64 KiB)
    {
        auto low = computeRateControlCaps(500);
        require(low.meanBitrateBps == 500000u, "500 kbps mean bps");
        require(low.maxBitrateBps == 625000u, "500 kbps max bps");
        require(low.bufferSizeBytes == 65536u, "500 kbps buffer floored at 64 KiB");

        auto mid = computeRateControlCaps(8000);
        require(mid.meanBitrateBps == 8000000u, "8 Mbps mean bps");
        require(mid.maxBitrateBps == 10000000u, "8 Mbps max bps");
        require(mid.bufferSizeBytes == 250000u, "8 Mbps ~250 ms buffer in bytes");

        auto odd = computeRateControlCaps(2500);
        require(odd.meanBitrateBps == 2500000u, "2.5 Mbps mean bps");
        require(odd.maxBitrateBps == 3125000u, "2.5 Mbps max bps");
        require(odd.bufferSizeBytes == 78124u && (odd.bufferSizeBytes & 1u) == 0u, "buffer is even-byte aligned");

        auto high = computeRateControlCaps(50000);
        require(high.meanBitrateBps == 50000000u, "50 Mbps mean bps");
        require(high.maxBitrateBps == 62500000u, "50 Mbps max bps");
        require(high.bufferSizeBytes == 1562500u, "50 Mbps ~250 ms buffer in bytes");

        auto under = computeRateControlCaps(100);
        require(under.meanBitrateBps == low.meanBitrateBps && under.maxBitrateBps == low.maxBitrateBps &&
                under.bufferSizeBytes == low.bufferSizeBytes, "bitrate clamped to min");
        auto over = computeRateControlCaps(999999);
        require(over.meanBitrateBps == high.meanBitrateBps && over.maxBitrateBps == high.maxBitrateBps &&
                over.bufferSizeBytes == high.bufferSizeBytes, "bitrate clamped to max");
    }

    // 9. Live forced-IDR 500 ms throttle (64-bit steady clock, no UINT32_MAX wrap)
    {
        require(shouldAllowForcedIdr(0, 0, false), "first forced IDR at t=0 allowed");
        require(shouldAllowForcedIdr(120, 0, false), "first forced IDR at t=120 allowed");
        require(!shouldAllowForcedIdr(0, 0, true), "repeat forced IDR at t=0 blocked");
        require(!shouldAllowForcedIdr(499, 0, true), "repeat forced IDR at 499 ms blocked");
        require(shouldAllowForcedIdr(500, 0, true), "repeat forced IDR at 500 ms allowed");
        require(!shouldAllowForcedIdr(999, 500, true), "repeat forced IDR inside second window blocked");
        require(shouldAllowForcedIdr(1000, 500, true), "repeat forced IDR at 1000 ms allowed");
        require(shouldAllowForcedIdr(1500, 500, true), "repeat forced IDR well after window allowed");
        require(!shouldAllowForcedIdr(400, 500, true), "clock-behind forced IDR blocked");

        // Across and past UINT32_MAX (~49.7 days uptime)
        constexpr uint64_t kPreWrap = 0xFFFFFFFFULL;
        constexpr uint64_t kWrap = 0x100000000ULL;
        constexpr uint64_t kPreWrapPlus499 = 0x1000001F2ULL;
        constexpr uint64_t kPreWrapPlus500 = 0x1000001F3ULL;
        constexpr uint64_t kWrapPlus500 = 0x1000001F4ULL;
        require(!shouldAllowForcedIdr(kWrap, kPreWrap, true), "1 ms across UINT32_MAX blocked");
        require(!shouldAllowForcedIdr(kPreWrapPlus499, kPreWrap, true), "499 ms across UINT32_MAX blocked");
        require(shouldAllowForcedIdr(kPreWrapPlus500, kPreWrap, true), "500 ms across UINT32_MAX allowed");
        require(!shouldAllowForcedIdr(kWrapPlus500 - 1ULL, kWrap, true), "499 ms past UINT32_MAX blocked");
        require(shouldAllowForcedIdr(kWrapPlus500, kWrap, true), "500 ms past UINT32_MAX allowed");

        // Pending throttled IDR retention state machine
        bool pending = false;
        bool hasLast = false;
        uint64_t lastMs = 0;

        auto d = evaluatePendingForcedIdr(pending, 100, lastMs, hasLast);
        require(!d.trigger && !d.keepPending, "idle state neither triggers nor stays pending");

        // First request fires immediately and clears pending.
        pending = true;
        d = evaluatePendingForcedIdr(pending, kPreWrap, lastMs, hasLast);
        require(d.trigger && !d.keepPending, "first pending IDR triggers immediately");
        pending = d.keepPending;
        lastMs = kPreWrap;
        hasLast = true;
        require(!pending, "pending cleared after first forced IDR");

        // Repeat request during 500 ms window (crossing UINT32_MAX) stays pending.
        pending = true;
        d = evaluatePendingForcedIdr(pending, kWrap, lastMs, hasLast);
        require(!d.trigger && d.keepPending, "throttled IDR at UINT32_MAX wrap retained pending");
        pending = d.keepPending;
        require(pending, "pending flag remains true while throttled");

        d = evaluatePendingForcedIdr(pending, kPreWrapPlus499, lastMs, hasLast);
        require(!d.trigger && d.keepPending, "throttled IDR at 499 ms retained pending");
        pending = d.keepPending;
        require(pending, "pending flag remains true at 499 ms");

        // Once 500 ms elapses, retained pending request fires and clears.
        d = evaluatePendingForcedIdr(pending, kPreWrapPlus500, lastMs, hasLast);
        require(d.trigger && !d.keepPending, "retained IDR fires at 500 ms across wrap");
        pending = d.keepPending;
        lastMs = kPreWrapPlus500;
        require(!pending, "pending cleared after retained IDR fires");

        // Subsequent request past UINT32_MAX stays pending until 500 ms later.
        pending = true;
        d = evaluatePendingForcedIdr(pending, kWrapPlus500, lastMs, hasLast);
        require(!d.trigger && d.keepPending, "request 1 ms after last IDR retained pending");
        pending = d.keepPending;
        d = evaluatePendingForcedIdr(pending, kPreWrapPlus500 + 500ULL, lastMs, hasLast);
        require(d.trigger && !d.keepPending, "request fires 500 ms past UINT32_MAX");
        pending = d.keepPending;
        require(!pending, "pending cleared after second retained IDR fires");

        // Clock-behind retains pending without triggering.
        pending = true;
        d = evaluatePendingForcedIdr(pending, kPreWrap, lastMs, hasLast);
        require(!d.trigger && d.keepPending, "clock-behind request retained pending");
    }

    std::cout << "STREAM_HOST_UNIT_TESTS_OK\n";
    return 0;
}
