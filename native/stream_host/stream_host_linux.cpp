#include "stream_host_protocol.h"

#include <arpa/inet.h>
#include <atomic>
#include <chrono>
#include <cmath>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <iostream>
#include <mutex>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <string>
#include <sys/socket.h>
#include <thread>
#include <unistd.h>
#include <vector>

namespace {

using namespace rigmesh::stream_host;

std::atomic<bool> g_forceIdr{false};
std::atomic<int> g_pendingBitrate{0};
std::atomic<int> g_drawMouse{1};
std::atomic<int> g_audioEnabled{1};
std::atomic<bool> g_quit{false};
std::mutex g_sendMutex;

bool sendAll(int fd, const uint8_t* data, size_t len) {
    size_t sent = 0;
    while (sent < len) {
        ssize_t n = ::send(fd, data + sent, len - sent, MSG_NOSIGNAL);
        if (n <= 0) {
            return false;
        }
        sent += static_cast<size_t>(n);
    }
    return true;
}

bool sendRmh1(int fd, uint8_t kind, uint8_t flags, uint16_t meta, uint32_t ptsMs, const uint8_t* payload, size_t len) {
    std::lock_guard<std::mutex> lock(g_sendMutex);
    Rmh1Header hdr{kind, flags, meta, static_cast<uint32_t>(len), ptsMs};
    auto raw = encodeRmh1Header(hdr);
    if (!sendAll(fd, raw.data(), raw.size())) {
        return false;
    }
    return len == 0 || sendAll(fd, payload, len);
}

int connectTcp(const std::string& hostPort) {
    std::string hp = hostPort;
    if (hp.rfind("tcp://", 0) == 0) {
        hp = hp.substr(6);
    }
    auto qpos = hp.find('?');
    if (qpos != std::string::npos) {
        hp = hp.substr(0, qpos);
    }
    auto colon = hp.rfind(':');
    if (colon == std::string::npos) {
        return -1;
    }
    std::string host = hp.substr(0, colon);
    int port = std::atoi(hp.substr(colon + 1).c_str());
    if (port <= 0 || port > 65535) {
        return -1;
    }

    int fd = ::socket(AF_INET, SOCK_STREAM, 0);
    if (fd < 0) {
        return -1;
    }
    int one = 1;
    ::setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof(one));
    int sndBuf = 4 * 1024 * 1024;
    ::setsockopt(fd, SOL_SOCKET, SO_SNDBUF, &sndBuf, sizeof(sndBuf));

    sockaddr_in addr{};
    addr.sin_family = AF_INET;
    addr.sin_port = htons(static_cast<uint16_t>(port));
    if (::inet_pton(AF_INET, host.c_str(), &addr.sin_addr) != 1) {
        ::close(fd);
        return -1;
    }
    if (::connect(fd, reinterpret_cast<sockaddr*>(&addr), sizeof(addr)) != 0) {
        ::close(fd);
        return -1;
    }
    return fd;
}

void startStdinControlThread() {
    std::thread([] {
        char buf[256];
        while (!g_quit.load() && std::fgets(buf, sizeof(buf), stdin) != nullptr) {
            auto cmd = parseControlCommand(buf);
            switch (cmd.type) {
                case ControlCmdType::Idr:
                    g_forceIdr.store(true);
                    break;
                case ControlCmdType::Bitrate:
                    g_pendingBitrate.store(cmd.value);
                    break;
                case ControlCmdType::DrawMouse:
                    g_drawMouse.store(cmd.value);
                    break;
                case ControlCmdType::Audio:
                    g_audioEnabled.store(cmd.value);
                    break;
                case ControlCmdType::Quit:
                    g_quit.store(true);
                    return;
                case ControlCmdType::Invalid:
                    break;
            }
        }
        g_quit.store(true);
    }).detach();
}

void printUsage(const char* argv0) {
    std::cout
        << "Usage: " << (argv0 ? argv0 : "rigmesh_stream_host") << " [options]\n"
        << "Options:\n"
        << "  --tcp <host:port>          Target RMH1 TCP endpoint\n"
        << "  --width <px>               Target width\n"
        << "  --height <px>              Target height\n"
        << "  --fps <N>                  Target frame rate (5-120, default 30)\n"
        << "  --bitrate <kbps>           Target bitrate in kbps (500-50000, default 4000)\n"
        << "  --gop <frames>             Keyframe interval (default 600)\n"
        << "  --draw-mouse <0|1>         Composite cursor (default 1)\n"
        << "  --audio <0|1>              Stream audio (default 1)\n"
        << "  --encoder <auto|hw|sw>     Encoder preference\n"
        << "  --display-index <N>        Capture display index (non-negative int, default 0)\n"
        << "  --virtual-display-only     Require a virtual/IDD display; refuse physical fallback\n"
        << "  --synthetic-test           Emit synthetic Annex-B H.264 + IMA-ADPCM frames\n"
        << "  --dry-run --self-test      Run protocol/codec self-test and exit\n"
        << "  -h, --help                 Show this help message\n";
}

int runSelfTest(int displayIndex, bool virtualDisplayOnly) {
    Rmh1Header in{kKindVideo, kFlagKeyframe, kMetaCodecH264, 12345u, 6789u};
    auto raw = encodeRmh1Header(in);
    Rmh1Header out{};
    if (!decodeRmh1Header(raw.data(), raw.size(), out) ||
        out.kind != in.kind || out.flags != in.flags || out.meta != in.meta ||
        out.payloadLen != in.payloadLen || out.ptsMs != in.ptsMs) {
        std::cerr << "RMH1 self-test failed\n";
        return 1;
    }
    if (parseControlCommand("IDR\n").type != ControlCmdType::Idr ||
        parseControlCommand("BITRATE 12000\n").value != 12000 ||
        parseControlCommand("DRAW_MOUSE 0\n").value != 0 ||
        parseControlCommand("AUDIO 1\n").value != 1 ||
        parseControlCommand("QUIT\n").type != ControlCmdType::Quit) {
        std::cerr << "Control parser self-test failed\n";
        return 1;
    }
    int parsedIdx = -1;
    if (!parseDisplayIndexArg("0", parsedIdx) || parsedIdx != 0 ||
        parseDisplayIndexArg("-1", parsedIdx) ||
        !isVirtualDisplayName("IddSampleDriver") ||
        isVirtualDisplayName("NVIDIA GeForce RTX 4090")) {
        std::cerr << "Display option self-test failed\n";
        return 1;
    }
    std::vector<int16_t> pcm(kAudioBlockSamples * 2);
    for (size_t i = 0; i < kAudioBlockSamples; ++i) {
        double t = static_cast<double>(i) / static_cast<double>(kAudioSampleRate);
        pcm[i * 2] = static_cast<int16_t>(std::sin(2.0 * 3.141592653589793 * 1000.0 * t) * 16000.0);
        pcm[i * 2 + 1] = static_cast<int16_t>(std::sin(2.0 * 3.141592653589793 * 440.0 * t) * 16000.0);
    }
    ImaAdpcmStereoEncoder enc;
    auto blk = enc.encodeBlock(pcm.data(), kAudioBlockSamples);
    std::vector<int16_t> dec;
    if (blk.size() != kAudioBlockHeaderBytes + kAudioBlockSamples ||
        !ImaAdpcmStereoDecoder::decodeBlock(blk.data(), blk.size(), dec) ||
        dec.size() != pcm.size()) {
        std::cerr << "ADPCM self-test failed\n";
        return 1;
    }
    std::cout << "SELF_TEST_OK backend=linux-synthetic-dry-run"
              << " display_index=" << displayIndex
              << " virtual_display_only=" << (virtualDisplayOnly ? 1 : 0) << "\n";
    std::cout.flush();
    return 0;
}

} // namespace

int main(int argc, char** argv) {
    std::string tcpAddr;
    int fps = 30;
    int bitrateKbps = 4000;
    int gop = 600;
    int displayIndex = 0;
    bool virtualDisplayOnly = false;
    bool drawMouse = true;
    bool audioEnabled = true;
    bool dryRun = false;
    bool selfTest = false;
    bool syntheticTest = false;
    bool showHelp = false;

    for (int i = 1; i < argc; ++i) {
        std::string arg = argv[i];
        if (arg == "--help" || arg == "-h") {
            showHelp = true;
        } else if (arg == "--tcp" && i + 1 < argc) {
            tcpAddr = argv[++i];
        } else if ((arg == "--width" || arg == "--height" || arg == "--encoder") && i + 1 < argc) {
            ++i;
        } else if (arg == "--fps" && i + 1 < argc) {
            fps = std::clamp(std::atoi(argv[++i]), 5, 120);
        } else if (arg == "--bitrate" && i + 1 < argc) {
            bitrateKbps = std::clamp(std::atoi(argv[++i]), 500, 50000);
        } else if (arg == "--gop" && i + 1 < argc) {
            gop = std::max(1, std::atoi(argv[++i]));
        } else if (arg == "--draw-mouse" && i + 1 < argc) {
            drawMouse = std::atoi(argv[++i]) != 0;
        } else if (arg == "--audio" && i + 1 < argc) {
            audioEnabled = std::atoi(argv[++i]) != 0;
        } else if (arg == "--display-index") {
            if (i + 1 >= argc) {
                std::cerr << "--display-index requires a non-negative integer\n";
                return 1;
            }
            if (!parseDisplayIndexArg(argv[++i], displayIndex)) {
                std::cerr << "Invalid --display-index value: must be a non-negative integer\n";
                return 1;
            }
        } else if (arg == "--virtual-display-only") {
            virtualDisplayOnly = true;
        } else if (arg == "--dry-run") {
            dryRun = true;
        } else if (arg == "--self-test") {
            selfTest = true;
        } else if (arg == "--synthetic-test") {
            syntheticTest = true;
        }
    }

    if (showHelp) {
        printUsage(argv[0]);
        return 0;
    }
    if (dryRun || selfTest) {
        return runSelfTest(displayIndex, virtualDisplayOnly);
    }
    if (!syntheticTest) {
        std::cerr << "Live capture is implemented on Windows (DXGI + Media Foundation); use --dry-run --self-test or --synthetic-test on Linux."
                  << " (display_index=" << displayIndex
                  << " virtual_display_only=" << (virtualDisplayOnly ? 1 : 0) << ")\n";
        return 2;
    }
    if (tcpAddr.empty()) {
        std::cerr << "--tcp is required\n";
        return 1;
    }

    std::cerr << "rigmesh_stream_host starting backend=linux-synthetic"
              << " display_index=" << displayIndex
              << " virtual_display_only=" << (virtualDisplayOnly ? 1 : 0)
              << " fps=" << fps
              << " bitrate_kbps=" << bitrateKbps
              << " gop=" << gop
              << " draw_mouse=" << (drawMouse ? 1 : 0)
              << " audio=" << (audioEnabled ? 1 : 0) << "\n";

    g_drawMouse.store(drawMouse ? 1 : 0);
    g_audioEnabled.store(audioEnabled ? 1 : 0);
    g_pendingBitrate.store(bitrateKbps);

    int fd = connectTcp(tcpAddr);
    if (fd < 0) {
        std::cerr << "Failed to connect to TCP endpoint\n";
        return 1;
    }

    startStdinControlThread();

    // Minimal Annex-B H.264 SPS + PPS + IDR / P-slice payloads for end-to-end framing tests
    const std::vector<uint8_t> spsPpsIdr = {
        0x00, 0x00, 0x00, 0x01, 0x67, 0x42, 0xE0, 0x1F, 0x8D, 0x68, 0x05, 0x00, 0x5B, 0xA1,
        0x00, 0x00, 0x00, 0x01, 0x68, 0xCE, 0x3C, 0x80,
        0x00, 0x00, 0x00, 0x01, 0x65, 0x88, 0x84, 0x00, 0x10, 0x20, 0x30, 0x40,
    };
    const std::vector<uint8_t> pSlice = {
        0x00, 0x00, 0x00, 0x01, 0x41, 0x9A, 0x24, 0x6C, 0x01, 0x02, 0x03, 0x04,
    };

    ImaAdpcmStereoEncoder audioEnc;
    std::vector<int16_t> pcm(kAudioBlockSamples * 2);
    uint64_t frameIdx = 0;
    const auto start = std::chrono::steady_clock::now();
    const auto interval = std::chrono::microseconds(1'000'000 / fps);
    uint32_t audioTick = 0;

    while (!g_quit.load()) {
        const auto now = std::chrono::steady_clock::now();
        const uint32_t ptsMs = static_cast<uint32_t>(
            std::chrono::duration_cast<std::chrono::milliseconds>(now - start).count());

        bool keyframe = (frameIdx == 0) || ((frameIdx % static_cast<uint64_t>(gop)) == 0) || g_forceIdr.exchange(false);
        const auto& vPayload = keyframe ? spsPpsIdr : pSlice;
        if (!sendRmh1(fd, kKindVideo, keyframe ? kFlagKeyframe : 0, kMetaCodecH264, ptsMs, vPayload.data(), vPayload.size())) {
            break;
        }
        frameIdx++;

        if (g_audioEnabled.load() != 0) {
            for (size_t i = 0; i < kAudioBlockSamples; ++i) {
                double t = static_cast<double>(audioTick * kAudioBlockSamples + i) / static_cast<double>(kAudioSampleRate);
                pcm[i * 2] = static_cast<int16_t>(std::sin(2.0 * 3.141592653589793 * 440.0 * t) * 8000.0);
                pcm[i * 2 + 1] = static_cast<int16_t>(std::sin(2.0 * 3.141592653589793 * 660.0 * t) * 8000.0);
            }
            audioTick++;
            auto blk = audioEnc.encodeBlock(pcm.data(), kAudioBlockSamples);
            if (!sendRmh1(fd, kKindAudio, 0, kMetaAudioImaAdpcm48kStereo, ptsMs, blk.data(), blk.size())) {
                break;
            }
        }

        // Sleep in 2 ms slices so IDR/QUIT respond quickly
        const auto deadline = now + interval;
        while (!g_quit.load() && !g_forceIdr.load()) {
            const auto rem = std::chrono::duration_cast<std::chrono::microseconds>(deadline - std::chrono::steady_clock::now());
            if (rem <= std::chrono::microseconds(0)) {
                break;
            }
            std::this_thread::sleep_for(std::min(rem, std::chrono::microseconds(2000)));
        }
    }

    ::close(fd);
    return 0;
}
