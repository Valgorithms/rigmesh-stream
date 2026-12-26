#pragma once

#include <algorithm>
#include <array>
#include <cctype>
#include <charconv>
#include <cstdint>
#include <cstring>
#include <string>
#include <string_view>
#include <vector>

namespace rigmesh::stream_host {

inline constexpr std::array<uint8_t, 4> kRmh1Magic = {'R', 'M', 'H', '1'};
inline constexpr size_t kRmh1HeaderSize = 16;
inline constexpr uint32_t kRmh1MaxPayloadBytes = 16u * 1024u * 1024u;

inline constexpr uint8_t kKindVideo = 1;
inline constexpr uint8_t kKindAudio = 2;
inline constexpr uint8_t kKindCursor = 3;

inline constexpr uint8_t kFlagKeyframe = 0x01;
inline constexpr uint8_t kFlagCursorVisible = 0x01;

inline constexpr uint16_t kMetaCodecH264 = 1;
inline constexpr uint16_t kMetaCodecH265 = 2;
inline constexpr uint16_t kMetaAudioImaAdpcm48kStereo = 1;

inline constexpr uint32_t kAudioSampleRate = 48000;
inline constexpr size_t kAudioChannels = 2;
inline constexpr size_t kAudioBlockSamples = 480; // 10 ms @ 48 kHz
inline constexpr size_t kAudioBlockHeaderBytes = 8;

struct Rmh1Header {
    uint8_t kind = 0;
    uint8_t flags = 0;
    uint16_t meta = 0;
    uint32_t payloadLen = 0;
    uint32_t ptsMs = 0;
};

inline std::array<uint8_t, kRmh1HeaderSize> encodeRmh1Header(const Rmh1Header& h) {
    std::array<uint8_t, kRmh1HeaderSize> out{};
    out[0] = kRmh1Magic[0];
    out[1] = kRmh1Magic[1];
    out[2] = kRmh1Magic[2];
    out[3] = kRmh1Magic[3];
    out[4] = h.kind;
    out[5] = h.flags;
    out[6] = static_cast<uint8_t>((h.meta >> 8) & 0xFFu);
    out[7] = static_cast<uint8_t>(h.meta & 0xFFu);
    out[8] = static_cast<uint8_t>((h.payloadLen >> 24) & 0xFFu);
    out[9] = static_cast<uint8_t>((h.payloadLen >> 16) & 0xFFu);
    out[10] = static_cast<uint8_t>((h.payloadLen >> 8) & 0xFFu);
    out[11] = static_cast<uint8_t>(h.payloadLen & 0xFFu);
    out[12] = static_cast<uint8_t>((h.ptsMs >> 24) & 0xFFu);
    out[13] = static_cast<uint8_t>((h.ptsMs >> 16) & 0xFFu);
    out[14] = static_cast<uint8_t>((h.ptsMs >> 8) & 0xFFu);
    out[15] = static_cast<uint8_t>(h.ptsMs & 0xFFu);
    return out;
}

inline bool decodeRmh1Header(const uint8_t* data, size_t len, Rmh1Header& out) {
    if (!data || len < kRmh1HeaderSize) {
        return false;
    }
    if (std::memcmp(data, kRmh1Magic.data(), 4) != 0) {
        return false;
    }
    const uint8_t kind = data[4];
    if (kind != kKindVideo && kind != kKindAudio && kind != kKindCursor) {
        return false;
    }
    const uint32_t payloadLen =
        (static_cast<uint32_t>(data[8]) << 24) |
        (static_cast<uint32_t>(data[9]) << 16) |
        (static_cast<uint32_t>(data[10]) << 8) |
        static_cast<uint32_t>(data[11]);
    if (payloadLen > kRmh1MaxPayloadBytes) {
        return false;
    }
    out.kind = kind;
    out.flags = data[5];
    out.meta = static_cast<uint16_t>((static_cast<uint16_t>(data[6]) << 8) | data[7]);
    out.payloadLen = payloadLen;
    out.ptsMs =
        (static_cast<uint32_t>(data[12]) << 24) |
        (static_cast<uint32_t>(data[13]) << 16) |
        (static_cast<uint32_t>(data[14]) << 8) |
        static_cast<uint32_t>(data[15]);
    return true;
}

enum class ControlCmdType {
    Invalid,
    Idr,
    Bitrate,
    DrawMouse,
    Audio,
    Quit,
};

struct ControlCommand {
    ControlCmdType type = ControlCmdType::Invalid;
    int value = 0;
};

inline std::string_view trimAscii(std::string_view sv) {
    while (!sv.empty() && std::isspace(static_cast<unsigned char>(sv.front()))) {
        sv.remove_prefix(1);
    }
    while (!sv.empty() && std::isspace(static_cast<unsigned char>(sv.back()))) {
        sv.remove_suffix(1);
    }
    return sv;
}

inline ControlCommand parseControlCommand(std::string_view line) {
    line = trimAscii(line);
    if (line.empty()) {
        return {};
    }
    if (line == "IDR") {
        return {ControlCmdType::Idr, 0};
    }
    if (line == "QUIT") {
        return {ControlCmdType::Quit, 0};
    }
    if (line.substr(0, 8) == "BITRATE ") {
        std::string_view arg = trimAscii(line.substr(8));
        int kbps = 0;
        auto [ptr, ec] = std::from_chars(arg.data(), arg.data() + arg.size(), kbps);
        if (ec != std::errc{} || ptr != arg.data() + arg.size()) {
            return {};
        }
        kbps = std::clamp(kbps, 500, 50000);
        return {ControlCmdType::Bitrate, kbps};
    }
    if (line.substr(0, 11) == "DRAW_MOUSE ") {
        std::string_view arg = trimAscii(line.substr(11));
        if (arg == "0") return {ControlCmdType::DrawMouse, 0};
        if (arg == "1") return {ControlCmdType::DrawMouse, 1};
        return {};
    }
    if (line.substr(0, 6) == "AUDIO ") {
        std::string_view arg = trimAscii(line.substr(6));
        if (arg == "0") return {ControlCmdType::Audio, 0};
        if (arg == "1") return {ControlCmdType::Audio, 1};
        return {};
    }
    return {};
}

inline constexpr int kMinBitrateKbps = 500;
inline constexpr int kMaxBitrateKbps = 50000;
inline constexpr uint32_t kMinVbvBufferBytes = 65536u;
inline constexpr uint64_t kDefaultMinIdrIntervalMs = 500u;

struct RateControlCaps {
    uint32_t meanBitrateBps = 0;
    uint32_t maxBitrateBps = 0;
    uint32_t bufferSizeBytes = 0;
};

// Computes Media Foundation H.264 rate-control caps from a target bitrate in kbps.
// Per Microsoft Codec API docs, CODECAPI_AVEncCommonBufferSize specifies the HRD/VBV
// buffer size in BYTES for H.264 (unlike MPEG-1/2 where it is in bits). We size it
// to ~250 ms at mean bitrate, floored at 64 KiB, and even-byte aligned (16-bit).
inline RateControlCaps computeRateControlCaps(int bitrateKbps) {
    const int clampedKbps = std::clamp(bitrateKbps, kMinBitrateKbps, kMaxBitrateKbps);
    const uint64_t kbps = static_cast<uint64_t>(clampedKbps);
    const uint32_t meanBps = static_cast<uint32_t>(kbps * 1000ull);
    const uint32_t maxBps = static_cast<uint32_t>(kbps * 1250ull); // 1.25x burst cap
    const uint32_t quarterSecBytes = static_cast<uint32_t>((kbps * 1000ull) / 8ull / 4ull);
    const uint32_t alignedBytes = std::max(kMinVbvBufferBytes, quarterSecBytes) & ~1u;
    return {meanBps, maxBps, alignedBytes};
}

// Returns true when a forced live IDR request should be issued.
// Always allows the first forced IDR (hasLastIdr == false), and blocks repeat
// requests until at least minIntervalMs have elapsed since lastIdrMs.
inline bool shouldAllowForcedIdr(
    uint64_t nowMs,
    uint64_t lastIdrMs,
    bool hasLastIdr,
    uint64_t minIntervalMs = kDefaultMinIdrIntervalMs
) {
    if (!hasLastIdr) {
        return true;
    }
    if (nowMs < lastIdrMs) {
        return false;
    }
    return (nowMs - lastIdrMs) >= minIntervalMs;
}

struct ForcedIdrDecision {
    bool trigger = false;
    bool keepPending = false;
};

// Evaluates whether a pending forced live IDR request should fire now.
// When pending is false, neither triggers nor keeps pending.
// When pending is true and throttled, returns {trigger: false, keepPending: true}
// so callers retain the request until minIntervalMs has elapsed.
// When allowed, returns {trigger: true, keepPending: false} so callers consume
// the pending flag and issue the keyframe.
inline ForcedIdrDecision evaluatePendingForcedIdr(
    bool pending,
    uint64_t nowMs,
    uint64_t lastIdrMs,
    bool hasLastIdr,
    uint64_t minIntervalMs = kDefaultMinIdrIntervalMs
) {
    if (!pending) {
        return {false, false};
    }
    if (!shouldAllowForcedIdr(nowMs, lastIdrMs, hasLastIdr, minIntervalMs)) {
        return {false, true};
    }
    return {true, false};
}

inline bool parseDisplayIndexArg(std::string_view sv, int& outIndex) {
    if (sv.empty()) {
        return false;
    }
    for (char ch : sv) {
        if (ch < '0' || ch > '9') {
            return false;
        }
    }
    int parsed = 0;
    auto [ptr, ec] = std::from_chars(sv.data(), sv.data() + sv.size(), parsed);
    if (ec != std::errc{} || ptr != sv.data() + sv.size() || parsed < 0) {
        return false;
    }
    outIndex = parsed;
    return true;
}

inline bool isAsciiAlnum(char ch) {
    const unsigned char c = static_cast<unsigned char>(ch);
    return (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9');
}

inline bool isDisplayNameSep(char ch) {
    return ch == ' ' || ch == '\t' || ch == '_' || ch == '-';
}

inline bool containsBoundedToken(std::string_view lower, std::string_view token) {
    size_t pos = 0;
    while ((pos = lower.find(token, pos)) != std::string_view::npos) {
        const bool leftOk = (pos == 0) || !isAsciiAlnum(lower[pos - 1]);
        const size_t end = pos + token.size();
        const bool rightOk = (end == lower.size()) || !isAsciiAlnum(lower[end]);
        if (leftOk && rightOk) {
            return true;
        }
        ++pos;
    }
    return false;
}

inline bool containsBoundedPair(std::string_view lower, std::string_view first, std::string_view second) {
    size_t pos = 0;
    while ((pos = lower.find(first, pos)) != std::string_view::npos) {
        const bool leftOk = (pos == 0) || !isAsciiAlnum(lower[pos - 1]);
        size_t sep = pos + first.size();
        if (leftOk && sep < lower.size() && isDisplayNameSep(lower[sep])) {
            while (sep < lower.size() && isDisplayNameSep(lower[sep])) {
                ++sep;
            }
            if (lower.substr(sep, second.size()) == second) {
                const size_t end = sep + second.size();
                if (end == lower.size() || !isAsciiAlnum(lower[end])) {
                    return true;
                }
            }
        }
        ++pos;
    }
    return false;
}

inline bool isVirtualDisplayName(std::string_view text) {
    if (text.empty()) {
        return false;
    }
    std::string lower;
    lower.reserve(text.size());
    for (char ch : text) {
        lower.push_back(static_cast<char>(std::tolower(static_cast<unsigned char>(ch))));
    }

    if (containsBoundedToken(lower, "iddsampledriver") ||
        containsBoundedToken(lower, "vkms") ||
        containsBoundedToken(lower, "dummy") ||
        containsBoundedToken(lower, "usbmmidd") ||
        containsBoundedToken(lower, "mttvdd")) {
        return true;
    }

    if (containsBoundedPair(lower, "indirect", "display") ||
        containsBoundedPair(lower, "idd", "driver") ||
        containsBoundedPair(lower, "virtual", "display") ||
        containsBoundedPair(lower, "virtual", "monitor") ||
        containsBoundedPair(lower, "parsec", "virtual") ||
        containsBoundedPair(lower, "sunshine", "virtual")) {
        return true;
    }

    // Match "idd sample driver" with space/underscore/hyphen separators
    {
        size_t pos = 0;
        while ((pos = lower.find("idd", pos)) != std::string::npos) {
            const bool leftOk = (pos == 0) || !isAsciiAlnum(lower[pos - 1]);
            size_t p = pos + 3;
            if (leftOk && p < lower.size() && isDisplayNameSep(lower[p])) {
                while (p < lower.size() && isDisplayNameSep(lower[p])) ++p;
                if (lower.compare(p, 6, "sample") == 0) {
                    p += 6;
                    if (p < lower.size() && isDisplayNameSep(lower[p])) {
                        while (p < lower.size() && isDisplayNameSep(lower[p])) ++p;
                        if (lower.compare(p, 6, "driver") == 0) {
                            const size_t end = p + 6;
                            if (end == lower.size() || !isAsciiAlnum(lower[end])) {
                                return true;
                            }
                        }
                    }
                }
            }
            ++pos;
        }
    }

    // Match "virtual-1", "virtual1", etc.
    {
        size_t pos = 0;
        while ((pos = lower.find("virtual", pos)) != std::string::npos) {
            const bool leftOk = (pos == 0) || !isAsciiAlnum(lower[pos - 1]);
            size_t p = pos + 7;
            if (leftOk && p < lower.size()) {
                if (lower[p] == '-') {
                    ++p;
                }
                size_t digitsStart = p;
                while (p < lower.size() && lower[p] >= '0' && lower[p] <= '9') {
                    ++p;
                }
                if (p > digitsStart && (p == lower.size() || !isAsciiAlnum(lower[p]))) {
                    return true;
                }
            }
            ++pos;
        }
    }

    return false;
}

inline constexpr std::array<int, 89> kImaStepTable = {
    7, 8, 9, 10, 11, 12, 13, 14, 16, 17,
    19, 21, 23, 25, 28, 31, 34, 37, 41, 45,
    50, 55, 60, 66, 73, 80, 88, 97, 107, 118,
    130, 143, 157, 173, 190, 209, 230, 253, 279, 307,
    337, 371, 408, 449, 494, 544, 598, 658, 724, 796,
    876, 963, 1060, 1166, 1282, 1411, 1552, 1707, 1878, 2066,
    2272, 2499, 2749, 3024, 3327, 3660, 4026, 4428, 4871, 5358,
    5894, 6484, 7132, 7845, 8630, 9493, 10442, 11487, 12635, 13899,
    15289, 16818, 18500, 20350, 22385, 24623, 27086, 29794, 32767
};

inline constexpr std::array<int, 16> kImaIndexTable = {
    -1, -1, -1, -1, 2, 4, 6, 8,
    -1, -1, -1, -1, 2, 4, 6, 8
};

struct ImaChannelState {
    int predictor = 0;
    int index = 0;

    uint8_t encodeSample(int16_t sample) {
        int diff = static_cast<int>(sample) - predictor;
        uint8_t nibble = 0;
        if (diff < 0) {
            nibble = 8;
            diff = -diff;
        }
        const int step = kImaStepTable[static_cast<size_t>(index)];
        int vpdiff = step >> 3;
        if (diff >= step) {
            nibble |= 4;
            diff -= step;
            vpdiff += step;
        }
        if (diff >= (step >> 1)) {
            nibble |= 2;
            diff -= (step >> 1);
            vpdiff += (step >> 1);
        }
        if (diff >= (step >> 2)) {
            nibble |= 1;
            vpdiff += (step >> 2);
        }
        predictor = (nibble & 8) ? (predictor - vpdiff) : (predictor + vpdiff);
        predictor = std::clamp(predictor, -32768, 32767);
        index = std::clamp(index + kImaIndexTable[nibble], 0, 88);
        return nibble;
    }

    int16_t decodeNibble(uint8_t nibble) {
        nibble &= 0x0Fu;
        const int step = kImaStepTable[static_cast<size_t>(index)];
        int vpdiff = step >> 3;
        if (nibble & 4) vpdiff += step;
        if (nibble & 2) vpdiff += (step >> 1);
        if (nibble & 1) vpdiff += (step >> 2);
        predictor = (nibble & 8) ? (predictor - vpdiff) : (predictor + vpdiff);
        predictor = std::clamp(predictor, -32768, 32767);
        index = std::clamp(index + kImaIndexTable[nibble], 0, 88);
        return static_cast<int16_t>(predictor);
    }
};

class ImaAdpcmStereoEncoder {
public:
    void reset() {
        left_ = {};
        right_ = {};
    }

    std::vector<uint8_t> encodeBlock(const int16_t* interleavedStereo, size_t numSamples) {
        std::vector<uint8_t> out(kAudioBlockHeaderBytes + numSamples);
        const int16_t predL = static_cast<int16_t>(left_.predictor);
        const int16_t predR = static_cast<int16_t>(right_.predictor);
        out[0] = static_cast<uint8_t>(predL & 0xFF);
        out[1] = static_cast<uint8_t>((static_cast<uint16_t>(predL) >> 8) & 0xFFu);
        out[2] = static_cast<uint8_t>(left_.index);
        out[3] = 0;
        out[4] = static_cast<uint8_t>(predR & 0xFF);
        out[5] = static_cast<uint8_t>((static_cast<uint16_t>(predR) >> 8) & 0xFFu);
        out[6] = static_cast<uint8_t>(right_.index);
        out[7] = 0;
        for (size_t i = 0; i < numSamples; ++i) {
            const uint8_t nL = left_.encodeSample(interleavedStereo[i * 2]);
            const uint8_t nR = right_.encodeSample(interleavedStereo[i * 2 + 1]);
            out[kAudioBlockHeaderBytes + i] = static_cast<uint8_t>((nL & 0x0Fu) | ((nR & 0x0Fu) << 4));
        }
        return out;
    }

private:
    ImaChannelState left_{};
    ImaChannelState right_{};
};

class ImaAdpcmStereoDecoder {
public:
    static bool decodeBlock(const uint8_t* data, size_t len, std::vector<int16_t>& outInterleaved) {
        if (!data || len < kAudioBlockHeaderBytes) {
            return false;
        }
        const uint16_t rawL = static_cast<uint16_t>(data[0]) | (static_cast<uint16_t>(data[1]) << 8);
        const uint16_t rawR = static_cast<uint16_t>(data[4]) | (static_cast<uint16_t>(data[5]) << 8);
        ImaChannelState left{static_cast<int16_t>(rawL), std::clamp(static_cast<int>(data[2]), 0, 88)};
        ImaChannelState right{static_cast<int16_t>(rawR), std::clamp(static_cast<int>(data[6]), 0, 88)};
        const size_t numSamples = len - kAudioBlockHeaderBytes;
        outInterleaved.resize(numSamples * 2);
        for (size_t i = 0; i < numSamples; ++i) {
            const uint8_t packed = data[kAudioBlockHeaderBytes + i];
            outInterleaved[i * 2] = left.decodeNibble(packed & 0x0Fu);
            outInterleaved[i * 2 + 1] = right.decodeNibble((packed >> 4) & 0x0Fu);
        }
        return true;
    }
};

inline bool findAnnexBStartCode(const uint8_t* data, size_t len, size_t from, size_t& outPos, size_t& outLen) {
    for (size_t i = from; i + 2 < len; ++i) {
        if (data[i] == 0 && data[i + 1] == 0) {
            if (data[i + 2] == 1) {
                outPos = i;
                outLen = 3;
                return true;
            }
            if (i + 3 < len && data[i + 2] == 0 && data[i + 3] == 1) {
                outPos = i;
                outLen = 4;
                return true;
            }
        }
    }
    return false;
}

inline std::vector<uint8_t> cacheSpsPpsAndNormalizeKeyframe(
    const uint8_t* data,
    size_t len,
    std::vector<uint8_t>& cachedSps,
    std::vector<uint8_t>& cachedPps,
    bool& outIsKeyframe
) {
    outIsKeyframe = false;
    bool hasSps = false;
    bool hasPps = false;

    size_t pos = 0;
    size_t scLen = 0;
    if (findAnnexBStartCode(data, len, 0, pos, scLen)) {
        while (true) {
            const size_t nalStart = pos + scLen;
            size_t nextPos = len;
            size_t nextScLen = 0;
            const bool foundNext = findAnnexBStartCode(data, len, nalStart, nextPos, nextScLen);
            const size_t nalEnd = foundNext ? nextPos : len;
            if (nalEnd > nalStart) {
                const uint8_t nalType = data[nalStart] & 0x1Fu;
                if (nalType == 7) {
                    hasSps = true;
                    cachedSps.assign({0, 0, 0, 1});
                    cachedSps.insert(cachedSps.end(), data + nalStart, data + nalEnd);
                } else if (nalType == 8) {
                    hasPps = true;
                    cachedPps.assign({0, 0, 0, 1});
                    cachedPps.insert(cachedPps.end(), data + nalStart, data + nalEnd);
                } else if (nalType == 5) {
                    outIsKeyframe = true;
                }
            }
            if (!foundNext) {
                break;
            }
            pos = nextPos;
            scLen = nextScLen;
        }
    }

    std::vector<uint8_t> out;
    if (outIsKeyframe && (!hasSps || !hasPps) && !cachedSps.empty() && !cachedPps.empty()) {
        out.reserve((hasSps ? 0 : cachedSps.size()) + (hasPps ? 0 : cachedPps.size()) + len);
        if (!hasSps) out.insert(out.end(), cachedSps.begin(), cachedSps.end());
        if (!hasPps) out.insert(out.end(), cachedPps.begin(), cachedPps.end());
    } else {
        out.reserve(len);
    }
    out.insert(out.end(), data, data + len);
    return out;
}

} // namespace rigmesh::stream_host
