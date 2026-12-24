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

    std::cout << "STREAM_HOST_UNIT_TESTS_OK\n";
    return 0;
}
