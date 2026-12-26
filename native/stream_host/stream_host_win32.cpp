// Windows 10/11 zero-dependency C++17 screen/audio capture host for Rigmesh.
// Pipeline: DXGI Desktop Duplication -> ID3D11VideoProcessor (VRAM BGRA->NV12)
//        -> Media Foundation H.264 MFT (hardware first, async/sync aware)
//        -> RMH1 framed TCP socket (TCP_NODELAY)
// Audio:    WASAPI loopback -> 48 kHz stereo IMA-ADPCM (10 ms blocks, silence-gated)

#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#ifndef NOMINMAX
#define NOMINMAX
#endif

#include "stream_host_protocol.h"

#include <winsock2.h>
#include <ws2tcpip.h>
#include <windows.h>

#include <d3d11.h>
#include <d3d10.h>
#include <dxgi1_2.h>
#include <mfapi.h>
#include <mfobjects.h>
#include <mferror.h>
#include <mfidl.h>
#include <mftransform.h>
#include <strmif.h>
#include <codecapi.h>
#include <mmdeviceapi.h>
#include <audioclient.h>
#include <mmreg.h>
#include <timeapi.h>

#include <algorithm>
#include <atomic>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <iostream>
#include <string>
#include <vector>

namespace {

using namespace rigmesh::stream_host;

// Minimal RAII COM pointer (avoids <wrl/client.h> so both MSVC and MinGW-w64 compile cleanly).
template <typename T>
class ComPtr {
public:
    ComPtr() = default;
    ComPtr(std::nullptr_t) {}
    explicit ComPtr(T* p) : ptr_(p) {}
    ComPtr(const ComPtr& other) : ptr_(other.ptr_) {
        if (ptr_) ptr_->AddRef();
    }
    ComPtr(ComPtr&& other) noexcept : ptr_(other.ptr_) {
        other.ptr_ = nullptr;
    }
    ~ComPtr() { Reset(); }

    ComPtr& operator=(const ComPtr& other) {
        if (this != &other) {
            Reset();
            ptr_ = other.ptr_;
            if (ptr_) ptr_->AddRef();
        }
        return *this;
    }
    ComPtr& operator=(ComPtr&& other) noexcept {
        if (this != &other) {
            Reset();
            ptr_ = other.ptr_;
            other.ptr_ = nullptr;
        }
        return *this;
    }

    T* Get() const { return ptr_; }
    T* operator->() const { return ptr_; }
    explicit operator bool() const { return ptr_ != nullptr; }

    T** GetAddressOf() {
        Reset();
        return &ptr_;
    }
    T** ReleaseAndGetAddressOf() {
        Reset();
        return &ptr_;
    }
    void Reset(T* p = nullptr) {
        if (ptr_) {
            ptr_->Release();
        }
        ptr_ = p;
    }

    template <typename U>
    HRESULT As(ComPtr<U>& out) const {
        if (!ptr_) return E_POINTER;
        return ptr_->QueryInterface(IID_PPV_ARGS(out.ReleaseAndGetAddressOf()));
    }

private:
    T* ptr_ = nullptr;
};

struct CriticalSectionLock {
    CRITICAL_SECTION cs{};
    CriticalSectionLock() { InitializeCriticalSection(&cs); }
    ~CriticalSectionLock() { DeleteCriticalSection(&cs); }
    void lock() { EnterCriticalSection(&cs); }
    void unlock() { LeaveCriticalSection(&cs); }
};

struct ScopedLock {
    CriticalSectionLock& m;
    explicit ScopedLock(CriticalSectionLock& lock) : m(lock) { m.lock(); }
    ~ScopedLock() { m.unlock(); }
};

struct TimerPeriodGuard {
    bool active = false;
    TimerPeriodGuard() { active = (timeBeginPeriod(1) == TIMERR_NOERROR); }
    ~TimerPeriodGuard() {
        if (active) timeEndPeriod(1);
    }
};

struct HostConfig {
    std::string tcpAddr;
    int width = 1280;
    int height = 720;
    int fps = 60;
    int bitrateKbps = 8000;
    int gop = 600;
    int displayIndex = 0;
    bool displayIndexExplicit = false;
    bool virtualDisplayOnly = false;
    bool drawMouse = true;
    bool audioEnabled = true;
    std::string encoderMode = "auto"; // auto | hw | sw
    bool dryRun = false;
    bool selfTest = false;
    bool syntheticTest = false;
    bool showHelp = false;
};

// Local GUID copies for cross-compiler MinGW/MSVC safety.
static const GUID kCodecApiLowLatencyMode = {0x9c27891a, 0xed7a, 0x4b5e, {0xa3, 0xe9, 0xb2, 0xbb, 0x3b, 0x21, 0x81, 0xd1}};
static const GUID kCodecApiRateControlMode = {0x1c0608e9, 0x370c, 0x4710, {0x8a, 0x58, 0xcb, 0x61, 0x81, 0xc4, 0x24, 0x23}};
static const GUID kCodecApiMeanBitRate = {0xf7222374, 0x2144, 0x4815, {0xb5, 0x50, 0xa3, 0x7f, 0x8e, 0x12, 0xee, 0x52}};
static const GUID kCodecApiMaxBitRate = {0x9651eae4, 0x39b9, 0x4ebf, {0x85, 0xef, 0xd7, 0xf4, 0x44, 0xec, 0x74, 0x65}};
static const GUID kCodecApiBufferSize = {0x0db96574, 0xb6a4, 0x4c8b, {0x81, 0x06, 0x37, 0x73, 0xde, 0x03, 0x10, 0xcd}};
static const GUID kCodecApiMpvGopSize = {0x95f31b26, 0x95a4, 0x41aa, {0x93, 0x03, 0x24, 0x6a, 0x7f, 0xc6, 0xee, 0xf1}};
static const GUID kCodecApiDefaultBPictureCount = {0x8d390aac, 0xdc5c, 0x4200, {0xb5, 0x7f, 0x81, 0x4d, 0x04, 0xba, 0xba, 0xb2}};
static const GUID kCodecApiQualityVsSpeed = {0x98332df8, 0x03cd, 0x476b, {0x89, 0xfa, 0x3f, 0x9e, 0x44, 0x2d, 0xec, 0x9f}};
static const GUID kCodecApiForceKeyFrame = {0x398c1b98, 0x8353, 0x475a, {0x9e, 0xf2, 0x8f, 0x26, 0x5d, 0x26, 0x03, 0x45}};
static const GUID kSubTypeIeeeFloat = {0x00000003, 0x0000, 0x0010, {0x80, 0x00, 0x00, 0xaa, 0x00, 0x38, 0x9b, 0x71}};
static const GUID kSubTypePcm = {0x00000001, 0x0000, 0x0010, {0x80, 0x00, 0x00, 0xaa, 0x00, 0x38, 0x9b, 0x71}};
static const GUID kMfTransformAsyncLocal = {0xf81a699a, 0x649a, 0x497d, {0x8c, 0x73, 0x29, 0xf8, 0xfe, 0xd6, 0xad, 0x7a}};
static const GUID kMfTransformAsyncUnlockLocal = {0xe5666d6b, 0x3422, 0x4eb6, {0xa4, 0x21, 0xda, 0x7d, 0xb1, 0xf8, 0xe2, 0x07}};

static constexpr UINT32 kRateControlCBR = 0; // eAVEncCommonRateControlMode_CBR
static constexpr UINT32 kH264ProfileBase = 66; // eAVEncH264VProfile_Base

std::atomic<bool> g_forceIdr{false};
std::atomic<int> g_pendingBitrate{0};
std::atomic<int> g_drawMouse{1};
std::atomic<int> g_audioEnabled{1};
std::atomic<bool> g_quit{false};
SOCKET g_sock = INVALID_SOCKET;
CriticalSectionLock g_sendLock;
std::chrono::steady_clock::time_point g_startTime;

uint64_t currentSteadyMs() {
    auto now = std::chrono::steady_clock::now();
    if (now <= g_startTime) {
        return 0u;
    }
    return static_cast<uint64_t>(
        std::chrono::duration_cast<std::chrono::milliseconds>(now - g_startTime).count());
}

uint32_t currentPtsMs() {
    return static_cast<uint32_t>(currentSteadyMs());
}

bool sendAll(SOCKET s, const uint8_t* data, size_t len) {
    size_t sent = 0;
    while (sent < len) {
        int chunk = static_cast<int>(std::min<size_t>(len - sent, 65536));
        int n = send(s, reinterpret_cast<const char*>(data + sent), chunk, 0);
        if (n <= 0) {
            return false;
        }
        sent += static_cast<size_t>(n);
    }
    return true;
}

bool sendRmh1(uint8_t kind, uint8_t flags, uint16_t meta, uint32_t ptsMs, const uint8_t* payload, size_t len) {
    ScopedLock lock(g_sendLock);
    if (g_sock == INVALID_SOCKET) {
        return false;
    }
    Rmh1Header hdr{kind, flags, meta, static_cast<uint32_t>(len), ptsMs};
    auto raw = encodeRmh1Header(hdr);
    if (!sendAll(g_sock, raw.data(), raw.size())) {
        return false;
    }
    return len == 0 || sendAll(g_sock, payload, len);
}

SOCKET connectTcpLoopback(const std::string& hostPort) {
    std::string hp = hostPort;
    if (hp.rfind("tcp://", 0) == 0) hp = hp.substr(6);
    auto qpos = hp.find('?');
    if (qpos != std::string::npos) hp = hp.substr(0, qpos);
    auto colon = hp.rfind(':');
    if (colon == std::string::npos) return INVALID_SOCKET;
    std::string host = hp.substr(0, colon);
    int port = std::atoi(hp.substr(colon + 1).c_str());
    if (port <= 0 || port > 65535) return INVALID_SOCKET;

    SOCKET s = socket(AF_INET, SOCK_STREAM, IPPROTO_TCP);
    if (s == INVALID_SOCKET) return INVALID_SOCKET;

    BOOL noDelay = TRUE;
    setsockopt(s, IPPROTO_TCP, TCP_NODELAY, reinterpret_cast<const char*>(&noDelay), sizeof(noDelay));
    int sndBuf = 4 * 1024 * 1024;
    setsockopt(s, SOL_SOCKET, SO_SNDBUF, reinterpret_cast<const char*>(&sndBuf), sizeof(sndBuf));

    sockaddr_in addr{};
    addr.sin_family = AF_INET;
    addr.sin_port = htons(static_cast<uint16_t>(port));
    if (inet_pton(AF_INET, host.c_str(), &addr.sin_addr) != 1) {
        closesocket(s);
        return INVALID_SOCKET;
    }
    if (connect(s, reinterpret_cast<const sockaddr*>(&addr), sizeof(addr)) != 0) {
        closesocket(s);
        return INVALID_SOCKET;
    }
    return s;
}

DWORD WINAPI stdinControlThreadProc(LPVOID) {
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
                return 0;
            case ControlCmdType::Invalid:
                break;
        }
    }
    g_quit.store(true);
    return 0;
}

struct CursorShapeCache {
    DXGI_OUTDUPL_POINTER_SHAPE_INFO info{};
    std::vector<uint8_t> data;
    bool valid = false;
};

void blendCursorOntoBgra(
    uint8_t* dst,
    UINT dstPitch,
    int boxW,
    int boxH,
    int srcStartX,
    int srcStartY,
    const CursorShapeCache& cursor
) {
    const int cw = static_cast<int>(cursor.info.Width);
    const int ch = static_cast<int>(cursor.info.Height);
    const UINT pitch = cursor.info.Pitch;
    const UINT type = cursor.info.Type;

    if (type == DXGI_OUTDUPL_POINTER_SHAPE_TYPE_COLOR) {
        for (int y = 0; y < boxH; ++y) {
            int sy = srcStartY + y;
            if (sy < 0 || sy >= ch) continue;
            uint8_t* drow = dst + static_cast<size_t>(y) * dstPitch;
            const uint8_t* srow = cursor.data.data() + static_cast<size_t>(sy) * pitch;
            for (int x = 0; x < boxW; ++x) {
                int sx = srcStartX + x;
                if (sx < 0 || sx >= cw) continue;
                const uint8_t* sp = srow + sx * 4;
                uint8_t* dp = drow + x * 4;
                uint32_t a = sp[3];
                if (a == 0) continue;
                if (a == 255) {
                    dp[0] = sp[0];
                    dp[1] = sp[1];
                    dp[2] = sp[2];
                    dp[3] = 255;
                } else {
                    uint32_t inv = 255u - a;
                    dp[0] = static_cast<uint8_t>((sp[0] * a + dp[0] * inv) / 255u);
                    dp[1] = static_cast<uint8_t>((sp[1] * a + dp[1] * inv) / 255u);
                    dp[2] = static_cast<uint8_t>((sp[2] * a + dp[2] * inv) / 255u);
                    dp[3] = 255;
                }
            }
        }
    } else if (type == DXGI_OUTDUPL_POINTER_SHAPE_TYPE_MASKED_COLOR) {
        for (int y = 0; y < boxH; ++y) {
            int sy = srcStartY + y;
            if (sy < 0 || sy >= ch) continue;
            uint8_t* drow = dst + static_cast<size_t>(y) * dstPitch;
            const uint8_t* srow = cursor.data.data() + static_cast<size_t>(sy) * pitch;
            for (int x = 0; x < boxW; ++x) {
                int sx = srcStartX + x;
                if (sx < 0 || sx >= cw) continue;
                const uint8_t* sp = srow + sx * 4;
                uint8_t* dp = drow + x * 4;
                if (sp[3] != 0) {
                    dp[0] ^= sp[0];
                    dp[1] ^= sp[1];
                    dp[2] ^= sp[2];
                } else {
                    dp[0] = sp[0];
                    dp[1] = sp[1];
                    dp[2] = sp[2];
                    dp[3] = 255;
                }
            }
        }
    } else if (type == DXGI_OUTDUPL_POINTER_SHAPE_TYPE_MONOCHROME) {
        const int halfH = ch / 2;
        for (int y = 0; y < boxH; ++y) {
            int sy = srcStartY + y;
            if (sy < 0 || sy >= halfH) continue;
            uint8_t* drow = dst + static_cast<size_t>(y) * dstPitch;
            const uint8_t* andRow = cursor.data.data() + static_cast<size_t>(sy) * pitch;
            const uint8_t* xorRow = cursor.data.data() + static_cast<size_t>(sy + halfH) * pitch;
            for (int x = 0; x < boxW; ++x) {
                int sx = srcStartX + x;
                if (sx < 0 || sx >= cw) continue;
                uint8_t mask = static_cast<uint8_t>(0x80u >> (sx & 7));
                bool andBit = (andRow[sx >> 3] & mask) != 0;
                bool xorBit = (xorRow[sx >> 3] & mask) != 0;
                uint8_t* dp = drow + x * 4;
                if (!andBit && !xorBit) {
                    dp[0] = 0; dp[1] = 0; dp[2] = 0; dp[3] = 255;
                } else if (!andBit && xorBit) {
                    dp[0] = 255; dp[1] = 255; dp[2] = 255; dp[3] = 255;
                } else if (andBit && xorBit) {
                    dp[0] ^= 0xFF; dp[1] ^= 0xFF; dp[2] ^= 0xFF;
                }
            }
        }
    }
}

bool setCodecUint32(ICodecAPI* api, const GUID& key, UINT32 value) {
    if (!api) return false;
    VARIANT v;
    VariantInit(&v);
    v.vt = VT_UI4;
    v.ulVal = value;
    HRESULT hr = api->SetValue(&key, &v);
    VariantClear(&v);
    return SUCCEEDED(hr);
}

bool setCodecBool(ICodecAPI* api, const GUID& key, BOOL value) {
    if (!api) return false;
    VARIANT v;
    VariantInit(&v);
    v.vt = VT_BOOL;
    v.boolVal = value ? VARIANT_TRUE : VARIANT_FALSE;
    HRESULT hr = api->SetValue(&key, &v);
    VariantClear(&v);
    return SUCCEEDED(hr);
}

void applyRateControlCaps(ICodecAPI* api, int bitrateKbps) {
    if (!api) return;
    const RateControlCaps caps = computeRateControlCaps(bitrateKbps);
    setCodecUint32(api, kCodecApiMeanBitRate, caps.meanBitrateBps);
    setCodecUint32(api, kCodecApiMaxBitRate, caps.maxBitrateBps);
    setCodecUint32(api, kCodecApiBufferSize, caps.bufferSizeBytes);
}

struct EncoderState {
    ComPtr<IMFTransform> mft;
    ComPtr<IMFMediaEventGenerator> events;
    ComPtr<ICodecAPI> codecApi;
    DWORD inputStreamId = 0;
    DWORD outputStreamId = 0;
    bool isAsync = false;
    bool useD3dInput = false;
    bool outputProvidesSamples = false;
    DWORD outputSampleSize = 0;
    int pendingInputRequests = 0;
    bool hasForcedIdr = false;
    uint64_t lastForcedIdrMs = 0;
    std::vector<uint8_t> cachedSps;
    std::vector<uint8_t> cachedPps;
};

bool initH264Encoder(
    const HostConfig& cfg,
    int outW,
    int outH,
    IMFDXGIDeviceManager* dxgiMgr,
    EncoderState& enc
) {
    MFT_REGISTER_TYPE_INFO outTypeInfo{};
    outTypeInfo.guidMajorType = MFMediaType_Video;
    outTypeInfo.guidSubtype = MFVideoFormat_H264;

    auto tryEnum = [&](UINT32 flags) -> bool {
        IMFActivate** activates = nullptr;
        UINT32 count = 0;
        HRESULT hr = MFTEnumEx(MFT_CATEGORY_VIDEO_ENCODER, flags, nullptr, &outTypeInfo, &activates, &count);
        if (FAILED(hr) || count == 0 || !activates) {
            return false;
        }
        bool ok = false;
        for (UINT32 i = 0; i < count && !ok; ++i) {
            ComPtr<IMFTransform> candidate;
            if (FAILED(activates[i]->ActivateObject(IID_PPV_ARGS(candidate.GetAddressOf())))) {
                continue;
            }
            ComPtr<IMFAttributes> attrs;
            bool isAsync = false;
            if (SUCCEEDED(candidate->GetAttributes(attrs.GetAddressOf())) && attrs) {
                UINT32 asyncVal = 0;
                if (SUCCEEDED(attrs->GetUINT32(kMfTransformAsyncLocal, &asyncVal)) && asyncVal != 0) {
                    isAsync = true;
                    attrs->SetUINT32(kMfTransformAsyncUnlockLocal, 1);
                }
                attrs->SetUINT32(MF_LOW_LATENCY, 1);
            }

            DWORD inCount = 0, outCount = 0;
            if (FAILED(candidate->GetStreamCount(&inCount, &outCount)) || inCount == 0 || outCount == 0) {
                continue;
            }
            DWORD inId = 0, outId = 0;
            if (FAILED(candidate->GetStreamIDs(1, &inId, 1, &outId))) {
                inId = 0;
                outId = 0;
            }

            bool useD3d = false;
            if (dxgiMgr) {
                if (SUCCEEDED(candidate->ProcessMessage(MFT_MESSAGE_SET_D3D_MANAGER, reinterpret_cast<ULONG_PTR>(dxgiMgr)))) {
                    useD3d = true;
                }
            }

            // Configure OUTPUT H.264 media type FIRST (required by MF encoders).
            ComPtr<IMFMediaType> outType;
            if (FAILED(MFCreateMediaType(outType.GetAddressOf()))) continue;
            outType->SetGUID(MF_MT_MAJOR_TYPE, MFMediaType_Video);
            outType->SetGUID(MF_MT_SUBTYPE, MFVideoFormat_H264);
            outType->SetUINT32(MF_MT_AVG_BITRATE, static_cast<UINT32>(cfg.bitrateKbps) * 1000u);
            outType->SetUINT32(MF_MT_INTERLACE_MODE, MFVideoInterlace_Progressive);
            MFSetAttributeSize(outType.Get(), MF_MT_FRAME_SIZE, static_cast<UINT32>(outW), static_cast<UINT32>(outH));
            MFSetAttributeRatio(outType.Get(), MF_MT_FRAME_RATE, static_cast<UINT32>(cfg.fps), 1u);
            MFSetAttributeRatio(outType.Get(), MF_MT_PIXEL_ASPECT_RATIO, 1u, 1u);
            outType->SetUINT32(MF_MT_MPEG2_PROFILE, kH264ProfileBase);
            if (FAILED(candidate->SetOutputType(outId, outType.Get(), 0))) {
                // Retry without explicit profile if a driver refuses base profile attr
                outType->DeleteItem(MF_MT_MPEG2_PROFILE);
                if (FAILED(candidate->SetOutputType(outId, outType.Get(), 0))) {
                    continue;
                }
            }

            // Configure INPUT NV12 media type SECOND.
            bool inOk = false;
            for (DWORD t = 0; ; ++t) {
                ComPtr<IMFMediaType> avail;
                if (FAILED(candidate->GetInputAvailableType(inId, t, avail.GetAddressOf()))) {
                    break;
                }
                GUID sub{};
                if (SUCCEEDED(avail->GetGUID(MF_MT_SUBTYPE, &sub)) && IsEqualGUID(sub, MFVideoFormat_NV12)) {
                    MFSetAttributeSize(avail.Get(), MF_MT_FRAME_SIZE, static_cast<UINT32>(outW), static_cast<UINT32>(outH));
                    MFSetAttributeRatio(avail.Get(), MF_MT_FRAME_RATE, static_cast<UINT32>(cfg.fps), 1u);
                    MFSetAttributeRatio(avail.Get(), MF_MT_PIXEL_ASPECT_RATIO, 1u, 1u);
                    avail->SetUINT32(MF_MT_INTERLACE_MODE, MFVideoInterlace_Progressive);
                    if (SUCCEEDED(candidate->SetInputType(inId, avail.Get(), 0))) {
                        inOk = true;
                        break;
                    }
                }
            }
            if (!inOk) {
                ComPtr<IMFMediaType> inType;
                if (SUCCEEDED(MFCreateMediaType(inType.GetAddressOf()))) {
                    inType->SetGUID(MF_MT_MAJOR_TYPE, MFMediaType_Video);
                    inType->SetGUID(MF_MT_SUBTYPE, MFVideoFormat_NV12);
                    inType->SetUINT32(MF_MT_INTERLACE_MODE, MFVideoInterlace_Progressive);
                    MFSetAttributeSize(inType.Get(), MF_MT_FRAME_SIZE, static_cast<UINT32>(outW), static_cast<UINT32>(outH));
                    MFSetAttributeRatio(inType.Get(), MF_MT_FRAME_RATE, static_cast<UINT32>(cfg.fps), 1u);
                    MFSetAttributeRatio(inType.Get(), MF_MT_PIXEL_ASPECT_RATIO, 1u, 1u);
                    inOk = SUCCEEDED(candidate->SetInputType(inId, inType.Get(), 0));
                }
            }
            if (!inOk) {
                continue;
            }

            static const GUID kIidCodecApi = {0x901db4c7, 0x31ce, 0x41a2, {0x85, 0xdc, 0x8f, 0xa0, 0xbf, 0x41, 0xb8, 0xda}};
            ComPtr<ICodecAPI> api;
            if (SUCCEEDED(candidate->QueryInterface(kIidCodecApi, reinterpret_cast<void**>(api.ReleaseAndGetAddressOf()))) && api) {
                setCodecBool(api.Get(), kCodecApiLowLatencyMode, TRUE);
                setCodecUint32(api.Get(), kCodecApiRateControlMode, kRateControlCBR);
                applyRateControlCaps(api.Get(), cfg.bitrateKbps);
                setCodecUint32(api.Get(), kCodecApiMpvGopSize, static_cast<UINT32>(cfg.gop));
                setCodecUint32(api.Get(), kCodecApiDefaultBPictureCount, 0u);
                setCodecUint32(api.Get(), kCodecApiQualityVsSpeed, 0u);
            }

            ComPtr<IMFMediaEventGenerator> evGen;
            if (isAsync && FAILED(candidate.As(evGen))) {
                continue;
            }

            MFT_OUTPUT_STREAM_INFO osi{};
            if (FAILED(candidate->GetOutputStreamInfo(outId, &osi))) {
                continue;
            }

            candidate->ProcessMessage(MFT_MESSAGE_NOTIFY_BEGIN_STREAMING, 0);
            candidate->ProcessMessage(MFT_MESSAGE_NOTIFY_START_OF_STREAM, 0);

            enc.mft = candidate;
            enc.events = evGen;
            enc.codecApi = api;
            enc.inputStreamId = inId;
            enc.outputStreamId = outId;
            enc.isAsync = isAsync;
            enc.useD3dInput = useD3d;
            enc.outputProvidesSamples = (osi.dwFlags & MFT_OUTPUT_STREAM_PROVIDES_SAMPLES) != 0;
            enc.outputSampleSize = osi.cbSize > 0 ? osi.cbSize : static_cast<DWORD>(outW * outH);
            ok = true;
        }
        for (UINT32 i = 0; i < count; ++i) {
            activates[i]->Release();
        }
        CoTaskMemFree(activates);
        return ok;
    };

    if (cfg.encoderMode != "sw") {
        if (tryEnum(MFT_ENUM_FLAG_HARDWARE | MFT_ENUM_FLAG_SORTANDFILTER)) {
            return true;
        }
        if (cfg.encoderMode == "hw") {
            return false;
        }
    }
    return tryEnum(MFT_ENUM_FLAG_SYNCMFT | MFT_ENUM_FLAG_ASYNCMFT | MFT_ENUM_FLAG_SORTANDFILTER);
}

bool emitEncodedSample(EncoderState& enc, IMFSample* sample) {
    if (!sample) return true;
    ComPtr<IMFMediaBuffer> buf;
    if (FAILED(sample->ConvertToContiguousBuffer(buf.GetAddressOf())) || !buf) {
        return true;
    }
    BYTE* ptr = nullptr;
    DWORD curLen = 0;
    if (FAILED(buf->Lock(&ptr, nullptr, &curLen)) || !ptr || curLen == 0) {
        if (ptr) buf->Unlock();
        return true;
    }
    UINT32 cleanPoint = 0;
    sample->GetUINT32(MFSampleExtension_CleanPoint, &cleanPoint);
    bool isKey = false;
    auto normalized = cacheSpsPpsAndNormalizeKeyframe(ptr, curLen, enc.cachedSps, enc.cachedPps, isKey);
    buf->Unlock();
    if (cleanPoint != 0) isKey = true;

    return sendRmh1(
        kKindVideo,
        isKey ? kFlagKeyframe : 0,
        kMetaCodecH264,
        currentPtsMs(),
        normalized.data(),
        normalized.size());
}

enum class OutputResult {
    Emitted,
    NeedMoreInput,
    Error,
};

OutputResult processOneOutput(EncoderState& enc) {
    for (int attempt = 0; attempt < 2; ++attempt) {
        MFT_OUTPUT_DATA_BUFFER odb{};
        odb.dwStreamID = enc.outputStreamId;
        ComPtr<IMFSample> ownSample;
        if (!enc.outputProvidesSamples) {
            if (FAILED(MFCreateSample(ownSample.GetAddressOf()))) return OutputResult::Error;
            ComPtr<IMFMediaBuffer> outBuf;
            if (FAILED(MFCreateMemoryBuffer(enc.outputSampleSize, outBuf.GetAddressOf()))) return OutputResult::Error;
            ownSample->AddBuffer(outBuf.Get());
            odb.pSample = ownSample.Get();
        }
        DWORD status = 0;
        HRESULT hr = enc.mft->ProcessOutput(0, 1, &odb, &status);
        if (odb.pEvents) {
            odb.pEvents->Release();
        }
        if (hr == MF_E_TRANSFORM_NEED_MORE_INPUT) {
            return OutputResult::NeedMoreInput;
        }
        if (hr == MF_E_TRANSFORM_STREAM_CHANGE) {
            ComPtr<IMFMediaType> newType;
            if (SUCCEEDED(enc.mft->GetOutputAvailableType(enc.outputStreamId, 0, newType.GetAddressOf()))) {
                enc.mft->SetOutputType(enc.outputStreamId, newType.Get(), 0);
            }
            continue;
        }
        if (FAILED(hr)) {
            return OutputResult::NeedMoreInput;
        }
        bool ok = emitEncodedSample(enc, odb.pSample);
        if (enc.outputProvidesSamples && odb.pSample) {
            odb.pSample->Release();
        }
        return ok ? OutputResult::Emitted : OutputResult::Error;
    }
    return OutputResult::NeedMoreInput;
}

bool drainSyncOutput(EncoderState& enc) {
    for (;;) {
        OutputResult res = processOneOutput(enc);
        if (res == OutputResult::NeedMoreInput) {
            return true;
        }
        if (res == OutputResult::Error) {
            return false;
        }
    }
}

bool submitSampleToMft(EncoderState& enc, IMFSample* sample) {
    int pendingBr = g_pendingBitrate.exchange(0);
    if (pendingBr > 0 && enc.codecApi) {
        applyRateControlCaps(enc.codecApi.Get(), pendingBr);
    }
    if (g_forceIdr.load()) {
        if (!enc.codecApi) {
            g_forceIdr.exchange(false);
        } else {
            const uint64_t throttleNowMs = currentSteadyMs();
            const ForcedIdrDecision decision =
                evaluatePendingForcedIdr(true, throttleNowMs, enc.lastForcedIdrMs, enc.hasForcedIdr);
            if (decision.trigger) {
                g_forceIdr.exchange(false);
                if (setCodecUint32(enc.codecApi.Get(), kCodecApiForceKeyFrame, 1u)) {
                    enc.lastForcedIdrMs = throttleNowMs;
                    enc.hasForcedIdr = true;
                }
            }
            // When decision.keepPending is true, retain g_forceIdr so the request
            // fires automatically once the throttle interval expires.
        }
    }

    if (!enc.isAsync) {
        HRESULT hr = enc.mft->ProcessInput(enc.inputStreamId, sample, 0);
        if (hr == MF_E_NOTACCEPTING) {
            if (!drainSyncOutput(enc)) return false;
            hr = enc.mft->ProcessInput(enc.inputStreamId, sample, 0);
        }
        if (FAILED(hr)) return true;
        return drainSyncOutput(enc);
    }

    auto drainNoWait = [&](bool& emittedAny) -> bool {
        while (!g_quit.load()) {
            ComPtr<IMFMediaEvent> ev;
            HRESULT hr = enc.events->GetEvent(MF_EVENT_FLAG_NO_WAIT, ev.GetAddressOf());
            if (FAILED(hr) || !ev) {
                break;
            }
            MediaEventType met = MEUnknown;
            ev->GetType(&met);
            if (met == METransformNeedInput) {
                enc.pendingInputRequests++;
            } else if (met == METransformHaveOutput) {
                OutputResult res = processOneOutput(enc);
                if (res == OutputResult::Error) return false;
                if (res == OutputResult::Emitted) emittedAny = true;
            } else if (met == MEError) {
                return false;
            }
        }
        return true;
    };

    // Step A: drain any already-queued events without blocking.
    bool emitted = false;
    if (!drainNoWait(emitted)) return false;

    // Step B: wait until at least one METransformNeedInput token is available.
    while (enc.pendingInputRequests == 0 && !g_quit.load()) {
        ComPtr<IMFMediaEvent> ev;
        HRESULT hr = enc.events->GetEvent(0, ev.GetAddressOf());
        if (FAILED(hr) || !ev) break;
        MediaEventType met = MEUnknown;
        ev->GetType(&met);
        if (met == METransformNeedInput) {
            enc.pendingInputRequests++;
        } else if (met == METransformHaveOutput) {
            OutputResult res = processOneOutput(enc);
            if (res == OutputResult::Error) return false;
        } else if (met == MEError) {
            return false;
        }
    }

    // Step C: consume one input token and submit sample.
    if (enc.pendingInputRequests > 0 && !g_quit.load()) {
        enc.pendingInputRequests--;
        if (FAILED(enc.mft->ProcessInput(enc.inputStreamId, sample, 0))) {
            return true;
        }
    }

    // Step D: drain immediately ready outputs/tokens; if neither fired yet, wait for one event.
    emitted = false;
    if (!drainNoWait(emitted)) return false;
    if (!emitted && enc.pendingInputRequests == 0 && !g_quit.load()) {
        ComPtr<IMFMediaEvent> ev;
        HRESULT hr = enc.events->GetEvent(0, ev.GetAddressOf());
        if (SUCCEEDED(hr) && ev) {
            MediaEventType met = MEUnknown;
            ev->GetType(&met);
            if (met == METransformNeedInput) {
                enc.pendingInputRequests++;
            } else if (met == METransformHaveOutput) {
                OutputResult res = processOneOutput(enc);
                if (res == OutputResult::Error) return false;
            } else if (met == MEError) {
                return false;
            }
        }
    }
    return true;
}

DWORD WINAPI wasapiLoopbackThreadProc(LPVOID) {
    HRESULT coHr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
    ComPtr<IMMDeviceEnumerator> enumerator;
    HRESULT hr = CoCreateInstance(
        __uuidof(MMDeviceEnumerator), nullptr, CLSCTX_ALL, IID_PPV_ARGS(enumerator.GetAddressOf()));
    if (FAILED(hr) || !enumerator) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }
    ComPtr<IMMDevice> device;
    if (FAILED(enumerator->GetDefaultAudioEndpoint(eRender, eConsole, device.GetAddressOf())) || !device) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }
    ComPtr<IAudioClient> client;
    if (FAILED(device->Activate(__uuidof(IAudioClient), CLSCTX_ALL, nullptr, reinterpret_cast<void**>(client.GetAddressOf()))) || !client) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }
    WAVEFORMATEX* wfx = nullptr;
    if (FAILED(client->GetMixFormat(&wfx)) || !wfx) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }
    const bool isExt = (wfx->wFormatTag == WAVE_FORMAT_EXTENSIBLE) && wfx->cbSize >= 22;
    const GUID subFmt = isExt ? reinterpret_cast<WAVEFORMATEXTENSIBLE*>(wfx)->SubFormat : GUID{};
    const bool isFloat = (wfx->wFormatTag == WAVE_FORMAT_IEEE_FLOAT) || (isExt && IsEqualGUID(subFmt, kSubTypeIeeeFloat));
    const bool isPcm16 = (wfx->wFormatTag == WAVE_FORMAT_PCM && wfx->wBitsPerSample == 16) ||
                         (isExt && IsEqualGUID(subFmt, kSubTypePcm) && wfx->wBitsPerSample == 16);
    const uint32_t srcRate = wfx->nSamplesPerSec;
    const uint32_t srcCh = wfx->nChannels;

    hr = client->Initialize(AUDCLNT_SHAREMODE_SHARED, AUDCLNT_STREAMFLAGS_LOOPBACK, 200000, 0, wfx, nullptr);
    CoTaskMemFree(wfx);
    if (FAILED(hr) || (!isFloat && !isPcm16) || srcRate == 0 || srcCh == 0) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }
    ComPtr<IAudioCaptureClient> capture;
    if (FAILED(client->GetService(IID_PPV_ARGS(capture.GetAddressOf()))) || !capture) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }
    if (FAILED(client->Start())) {
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 0;
    }

    ImaAdpcmStereoEncoder adpcm;
    std::vector<int16_t> accum;
    accum.reserve(kAudioBlockSamples * 4);
    double resamplePos = 0.0;
    const double resampleStep = static_cast<double>(srcRate) / static_cast<double>(kAudioSampleRate);
    size_t silentSamples = 0;
    constexpr size_t kSilenceHangover = 4800; // 100 ms @ 48 kHz

    while (!g_quit.load()) {
        UINT32 pktFrames = 0;
        if (FAILED(capture->GetNextPacketSize(&pktFrames))) {
            break;
        }
        while (pktFrames > 0 && !g_quit.load()) {
            BYTE* data = nullptr;
            UINT32 numFrames = 0;
            DWORD flags = 0;
            if (FAILED(capture->GetBuffer(&data, &numFrames, &flags, nullptr, nullptr))) {
                break;
            }
            const bool isSilentFlag = (flags & AUDCLNT_BUFFERFLAGS_SILENT) != 0;
            std::vector<int16_t> srcStereo(numFrames * 2, 0);
            if (!isSilentFlag && data) {
                for (UINT32 i = 0; i < numFrames; ++i) {
                    int16_t l = 0, r = 0;
                    if (isFloat) {
                        const float* fp = reinterpret_cast<const float*>(data) + static_cast<size_t>(i) * srcCh;
                        float fl = std::clamp(fp[0], -1.0f, 1.0f);
                        float fr = srcCh >= 2 ? std::clamp(fp[1], -1.0f, 1.0f) : fl;
                        l = static_cast<int16_t>(fl * 32767.0f);
                        r = static_cast<int16_t>(fr * 32767.0f);
                    } else {
                        const int16_t* sp = reinterpret_cast<const int16_t*>(data) + static_cast<size_t>(i) * srcCh;
                        l = sp[0];
                        r = srcCh >= 2 ? sp[1] : l;
                    }
                    srcStereo[i * 2] = l;
                    srcStereo[i * 2 + 1] = r;
                }
            }
            capture->ReleaseBuffer(numFrames);

            // Linear resample srcRate -> 48 kHz
            if (numFrames > 0) {
                while (resamplePos < static_cast<double>(numFrames)) {
                    size_t idx0 = static_cast<size_t>(resamplePos);
                    size_t idx1 = std::min<size_t>(idx0 + 1, numFrames - 1);
                    double frac = resamplePos - static_cast<double>(idx0);
                    int16_t l = static_cast<int16_t>(srcStereo[idx0 * 2] * (1.0 - frac) + srcStereo[idx1 * 2] * frac);
                    int16_t r = static_cast<int16_t>(srcStereo[idx0 * 2 + 1] * (1.0 - frac) + srcStereo[idx1 * 2 + 1] * frac);
                    accum.push_back(l);
                    accum.push_back(r);
                    resamplePos += resampleStep;
                }
                resamplePos -= static_cast<double>(numFrames);
            }

            while (accum.size() >= kAudioBlockSamples * 2) {
                int peak = 0;
                for (size_t i = 0; i < kAudioBlockSamples * 2; ++i) {
                    int a = std::abs(static_cast<int>(accum[i]));
                    if (a > peak) peak = a;
                }
                if (peak <= 2) {
                    silentSamples += kAudioBlockSamples;
                } else {
                    silentSamples = 0;
                }
                if (g_audioEnabled.load() != 0 && silentSamples < kSilenceHangover) {
                    auto blk = adpcm.encodeBlock(accum.data(), kAudioBlockSamples);
                    if (!sendRmh1(kKindAudio, 0, kMetaAudioImaAdpcm48kStereo, currentPtsMs(), blk.data(), blk.size())) {
                        g_quit.store(true);
                        break;
                    }
                }
                accum.erase(accum.begin(), accum.begin() + static_cast<ptrdiff_t>(kAudioBlockSamples * 2));
            }
            if (FAILED(capture->GetNextPacketSize(&pktFrames))) {
                pktFrames = 0;
            }
        }
        Sleep(5);
    }

    client->Stop();
    if (SUCCEEDED(coHr)) CoUninitialize();
    return 0;
}

void printUsage(const char* argv0) {
    std::cout
        << "Usage: " << (argv0 ? argv0 : "rigmesh_stream_host.exe") << " [options]\n"
        << "Options:\n"
        << "  --tcp <host:port>          Target RMH1 TCP loopback endpoint\n"
        << "  --width <px>               Target max width (160-3840, default 1280)\n"
        << "  --height <px>              Target max height (120-2160, default 720)\n"
        << "  --fps <N>                  Target frame rate (5-120, default 60)\n"
        << "  --bitrate <kbps>           Target bitrate in kbps (500-50000, default 8000)\n"
        << "  --gop <frames>             Keyframe interval (default 600)\n"
        << "  --draw-mouse <0|1>         Composite cursor (default 1)\n"
        << "  --audio <0|1>              Stream WASAPI loopback audio (default 1)\n"
        << "  --encoder <auto|hw|sw>     Media Foundation encoder mode (default auto)\n"
        << "  --display-index <N>        DXGI output index (non-negative int, default 0)\n"
        << "  --virtual-display-only     Require a virtual/IDD display; refuse physical fallback\n"
        << "  --synthetic-test           Emit synthetic Annex-B H.264 + IMA-ADPCM frames\n"
        << "  --dry-run --self-test      Run protocol/codec self-test and exit\n"
        << "  -h, --help                 Show this help message\n";
}

std::string wideToUtf8(const wchar_t* ws) {
    if (!ws || ws[0] == L'\0') {
        return {};
    }
    int needed = WideCharToMultiByte(CP_UTF8, 0, ws, -1, nullptr, 0, nullptr, nullptr);
    if (needed <= 1) {
        return {};
    }
    std::string out(static_cast<size_t>(needed - 1), '\0');
    WideCharToMultiByte(CP_UTF8, 0, ws, -1, &out[0], needed, nullptr, nullptr);
    return out;
}

struct EnumeratedDxgiDisplay {
    int globalIndex = 0;
    ComPtr<IDXGIAdapter1> adapter;
    ComPtr<IDXGIOutput> output;
    bool isVirtual = false;
};

bool selectDxgiDisplay(
    const HostConfig& cfg,
    ComPtr<IDXGIAdapter1>& outAdapter,
    ComPtr<IDXGIOutput>& outOutput,
    int& outSelectedIndex,
    bool& outIsVirtual,
    std::string& outError
) {
    ComPtr<IDXGIFactory1> factory;
    if (FAILED(CreateDXGIFactory1(IID_PPV_ARGS(factory.GetAddressOf()))) || !factory) {
        outError = "CreateDXGIFactory1 failed";
        return false;
    }

    std::vector<EnumeratedDxgiDisplay> displays;
    for (UINT adapterIdx = 0; ; ++adapterIdx) {
        ComPtr<IDXGIAdapter1> adapter;
        HRESULT ahr = factory->EnumAdapters1(adapterIdx, adapter.GetAddressOf());
        if (ahr == DXGI_ERROR_NOT_FOUND) {
            break;
        }
        if (FAILED(ahr) || !adapter) {
            continue;
        }
        DXGI_ADAPTER_DESC1 adapterDesc{};
        std::string adapterName;
        if (SUCCEEDED(adapter->GetDesc1(&adapterDesc))) {
            adapterName = wideToUtf8(adapterDesc.Description);
        }

        for (UINT outputIdx = 0; ; ++outputIdx) {
            ComPtr<IDXGIOutput> output;
            HRESULT ohr = adapter->EnumOutputs(outputIdx, output.GetAddressOf());
            if (ohr == DXGI_ERROR_NOT_FOUND) {
                break;
            }
            if (FAILED(ohr) || !output) {
                continue;
            }
            DXGI_OUTPUT_DESC outputDesc{};
            std::string outputName;
            if (SUCCEEDED(output->GetDesc(&outputDesc))) {
                outputName = wideToUtf8(outputDesc.DeviceName);
            }
            const bool isVirtual = isVirtualDisplayName(adapterName) || isVirtualDisplayName(outputName);
            displays.push_back(EnumeratedDxgiDisplay{
                static_cast<int>(displays.size()),
                adapter,
                output,
                isVirtual,
            });
        }
    }

    if (displays.empty()) {
        outError = cfg.virtualDisplayOnly
            ? "No virtual/IDD display detected (0 DXGI outputs); refusing fallback"
            : "No DXGI display outputs detected";
        return false;
    }

    const EnumeratedDxgiDisplay* chosen = nullptr;
    if (cfg.virtualDisplayOnly) {
        if (cfg.displayIndexExplicit) {
            if (cfg.displayIndex < 0 || static_cast<size_t>(cfg.displayIndex) >= displays.size()) {
                outError = "Invalid --display-index " + std::to_string(cfg.displayIndex) +
                    ": detected " + std::to_string(displays.size()) + " DXGI output(s)";
                return false;
            }
            const auto& candidate = displays[static_cast<size_t>(cfg.displayIndex)];
            if (!candidate.isVirtual) {
                outError = "Requested --display-index " + std::to_string(cfg.displayIndex) +
                    " is physical, but --virtual-display-only was specified; refusing fallback";
                return false;
            }
            chosen = &candidate;
        } else {
            for (const auto& candidate : displays) {
                if (candidate.isVirtual) {
                    chosen = &candidate;
                    break;
                }
            }
            if (!chosen) {
                outError = "No virtual/IDD display adapter/output detected (--virtual-display-only); refusing fallback to physical monitor";
                return false;
            }
        }
    } else {
        if (cfg.displayIndex < 0 || static_cast<size_t>(cfg.displayIndex) >= displays.size()) {
            outError = "Invalid --display-index " + std::to_string(cfg.displayIndex) +
                ": detected " + std::to_string(displays.size()) + " DXGI output(s)";
            return false;
        }
        chosen = &displays[static_cast<size_t>(cfg.displayIndex)];
    }

    outAdapter = chosen->adapter;
    outOutput = chosen->output;
    outSelectedIndex = chosen->globalIndex;
    outIsVirtual = chosen->isVirtual;
    return true;
}

int runSelfTest(const HostConfig& cfg) {
    Rmh1Header in{kKindVideo, kFlagKeyframe, kMetaCodecH264, 4096u, 1000u};
    auto raw = encodeRmh1Header(in);
    Rmh1Header out{};
    if (!decodeRmh1Header(raw.data(), raw.size(), out) || out.payloadLen != 4096u) {
        std::cerr << "RMH1 self-test failed\n";
        return 1;
    }
    if (parseControlCommand("IDR\n").type != ControlCmdType::Idr ||
        parseControlCommand("BITRATE 16000\n").value != 16000) {
        std::cerr << "Control self-test failed\n";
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
    if (blk.size() != 488 || !ImaAdpcmStereoDecoder::decodeBlock(blk.data(), blk.size(), dec)) {
        std::cerr << "ADPCM self-test failed\n";
        return 1;
    }
    HRESULT coHr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);
    HRESULT mfHr = MFStartup(MF_VERSION);
    if (SUCCEEDED(mfHr)) {
        MFShutdown();
    }
    if (SUCCEEDED(coHr)) {
        CoUninitialize();
    }
    std::cout << "SELF_TEST_OK backend=win32-dxgi-mf-dry-run"
              << " display_index=" << cfg.displayIndex
              << " virtual_display_only=" << (cfg.virtualDisplayOnly ? 1 : 0) << "\n";
    std::cout.flush();
    return 0;
}

int runSyntheticMode(const HostConfig& cfg) {
    std::cerr << "rigmesh_stream_host starting backend=win32-synthetic"
              << " display_index=" << cfg.displayIndex
              << " virtual_display_only=" << (cfg.virtualDisplayOnly ? 1 : 0)
              << " fps=" << cfg.fps
              << " bitrate_kbps=" << cfg.bitrateKbps
              << " gop=" << cfg.gop
              << " draw_mouse=" << (cfg.drawMouse ? 1 : 0)
              << " audio=" << (cfg.audioEnabled ? 1 : 0) << "\n";

    TimerPeriodGuard timerGuard;
    g_drawMouse.store(cfg.drawMouse ? 1 : 0);
    g_audioEnabled.store(cfg.audioEnabled ? 1 : 0);
    g_pendingBitrate.store(cfg.bitrateKbps);
    g_quit.store(false);
    g_forceIdr.store(false);
    g_startTime = std::chrono::steady_clock::now();

    WSADATA wsaData{};
    if (WSAStartup(MAKEWORD(2, 2), &wsaData) != 0) {
        std::cerr << "WSAStartup failed\n";
        return 1;
    }
    g_sock = connectTcpLoopback(cfg.tcpAddr);
    if (g_sock == INVALID_SOCKET) {
        std::cerr << "Failed to connect TCP loopback\n";
        WSACleanup();
        return 1;
    }

    HANDLE stdinThread = CreateThread(nullptr, 0, stdinControlThreadProc, nullptr, 0, nullptr);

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
    uint32_t audioTick = 0;
    const auto interval = std::chrono::microseconds(1'000'000 / std::max(1, cfg.fps));

    while (!g_quit.load()) {
        const auto now = std::chrono::steady_clock::now();
        const uint32_t ptsMs = currentPtsMs();

        bool keyframe = (frameIdx == 0) || ((frameIdx % static_cast<uint64_t>(cfg.gop)) == 0) || g_forceIdr.exchange(false);
        const auto& vPayload = keyframe ? spsPpsIdr : pSlice;
        if (!sendRmh1(kKindVideo, keyframe ? kFlagKeyframe : 0, kMetaCodecH264, ptsMs, vPayload.data(), vPayload.size())) {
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
            if (!sendRmh1(kKindAudio, 0, kMetaAudioImaAdpcm48kStereo, ptsMs, blk.data(), blk.size())) {
                break;
            }
        }

        // Sleep in <=2 ms slices so IDR/QUIT respond quickly
        const auto deadline = now + interval;
        while (!g_quit.load() && !g_forceIdr.load()) {
            const auto current = std::chrono::steady_clock::now();
            if (current >= deadline) {
                break;
            }
            const auto remMs = std::chrono::duration_cast<std::chrono::milliseconds>(deadline - current).count();
            Sleep(static_cast<DWORD>(std::clamp<long long>(remMs, 1, 2)));
        }
    }

    g_quit.store(true);
    {
        ScopedLock lock(g_sendLock);
        if (g_sock != INVALID_SOCKET) {
            closesocket(g_sock);
            g_sock = INVALID_SOCKET;
        }
    }
    if (stdinThread) {
        CloseHandle(stdinThread);
    }
    WSACleanup();
    return 0;
}

} // namespace

int main(int argc, char** argv) {
    HostConfig cfg;
    for (int i = 1; i < argc; ++i) {
        std::string arg = argv[i];
        if (arg == "--help" || arg == "-h") {
            cfg.showHelp = true;
        } else if (arg == "--tcp" && i + 1 < argc) {
            cfg.tcpAddr = argv[++i];
        } else if (arg == "--width" && i + 1 < argc) {
            cfg.width = std::clamp(std::atoi(argv[++i]), 160, 3840);
        } else if (arg == "--height" && i + 1 < argc) {
            cfg.height = std::clamp(std::atoi(argv[++i]), 120, 2160);
        } else if (arg == "--fps" && i + 1 < argc) {
            cfg.fps = std::clamp(std::atoi(argv[++i]), 5, 120);
        } else if (arg == "--bitrate" && i + 1 < argc) {
            cfg.bitrateKbps = std::clamp(std::atoi(argv[++i]), 500, 50000);
        } else if (arg == "--gop" && i + 1 < argc) {
            cfg.gop = std::max(1, std::atoi(argv[++i]));
        } else if (arg == "--draw-mouse" && i + 1 < argc) {
            cfg.drawMouse = std::atoi(argv[++i]) != 0;
        } else if (arg == "--audio" && i + 1 < argc) {
            cfg.audioEnabled = std::atoi(argv[++i]) != 0;
        } else if (arg == "--encoder" && i + 1 < argc) {
            cfg.encoderMode = argv[++i];
        } else if (arg == "--display-index") {
            if (i + 1 >= argc) {
                std::cerr << "--display-index requires a non-negative integer\n";
                return 1;
            }
            if (!parseDisplayIndexArg(argv[++i], cfg.displayIndex)) {
                std::cerr << "Invalid --display-index value: must be a non-negative integer\n";
                return 1;
            }
            cfg.displayIndexExplicit = true;
        } else if (arg == "--virtual-display-only") {
            cfg.virtualDisplayOnly = true;
        } else if (arg == "--dry-run") {
            cfg.dryRun = true;
        } else if (arg == "--self-test") {
            cfg.selfTest = true;
        } else if (arg == "--synthetic-test") {
            cfg.syntheticTest = true;
        }
    }

    if (cfg.showHelp) {
        printUsage(argv[0]);
        return 0;
    }
    if (cfg.dryRun || cfg.selfTest) {
        return runSelfTest(cfg);
    }
    if (cfg.tcpAddr.empty()) {
        std::cerr << "--tcp is required\n";
        return 1;
    }
    if (cfg.syntheticTest) {
        return runSyntheticMode(cfg);
    }

    HRESULT coHr = CoInitializeEx(nullptr, COINIT_MULTITHREADED);

    ComPtr<IDXGIAdapter1> selectedAdapter;
    ComPtr<IDXGIOutput> selectedOutput;
    int selectedDisplayIndex = cfg.displayIndex;
    bool selectedIsVirtual = false;
    std::string displayError;
    if (!selectDxgiDisplay(cfg, selectedAdapter, selectedOutput, selectedDisplayIndex, selectedIsVirtual, displayError)) {
        std::cerr << displayError << "\n";
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 1;
    }

    std::cerr << "rigmesh_stream_host starting backend=win32-dxgi-mf"
              << " display_index=" << selectedDisplayIndex
              << " is_virtual=" << (selectedIsVirtual ? 1 : 0)
              << " virtual_display_only=" << (cfg.virtualDisplayOnly ? 1 : 0)
              << " fps=" << cfg.fps
              << " bitrate_kbps=" << cfg.bitrateKbps
              << " gop=" << cfg.gop
              << " draw_mouse=" << (cfg.drawMouse ? 1 : 0)
              << " audio=" << (cfg.audioEnabled ? 1 : 0) << "\n";

    SetPriorityClass(GetCurrentProcess(), ABOVE_NORMAL_PRIORITY_CLASS);
    TimerPeriodGuard timerGuard;
    g_drawMouse.store(cfg.drawMouse ? 1 : 0);
    g_audioEnabled.store(cfg.audioEnabled ? 1 : 0);
    g_startTime = std::chrono::steady_clock::now();

    WSADATA wsaData{};
    if (WSAStartup(MAKEWORD(2, 2), &wsaData) != 0) {
        std::cerr << "WSAStartup failed\n";
        selectedOutput.Reset();
        selectedAdapter.Reset();
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 1;
    }
    g_sock = connectTcpLoopback(cfg.tcpAddr);
    if (g_sock == INVALID_SOCKET) {
        std::cerr << "Failed to connect TCP loopback\n";
        WSACleanup();
        selectedOutput.Reset();
        selectedAdapter.Reset();
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 1;
    }

    HANDLE stdinThread = CreateThread(nullptr, 0, stdinControlThreadProc, nullptr, 0, nullptr);
    HANDLE audioThread = nullptr;
    if (cfg.audioEnabled) {
        audioThread = CreateThread(nullptr, 0, wasapiLoopbackThreadProc, nullptr, 0, nullptr);
    }

    HRESULT mfHr = MFStartup(MF_VERSION);
    if (FAILED(mfHr)) {
        std::cerr << "MFStartup failed\n";
        g_quit.store(true);
        closesocket(g_sock);
        g_sock = INVALID_SOCKET;
        if (audioThread) {
            WaitForSingleObject(audioThread, 500);
            CloseHandle(audioThread);
        }
        if (stdinThread) {
            CloseHandle(stdinThread);
        }
        WSACleanup();
        selectedOutput.Reset();
        selectedAdapter.Reset();
        if (SUCCEEDED(coHr)) CoUninitialize();
        return 1;
    }

    int exitCode = 0;
    {
        ComPtr<ID3D11Device> device;
        ComPtr<ID3D11DeviceContext> ctx;
        const D3D_FEATURE_LEVEL levels[] = {D3D_FEATURE_LEVEL_11_1, D3D_FEATURE_LEVEL_11_0};
        D3D_FEATURE_LEVEL gotLevel = D3D_FEATURE_LEVEL_11_0;
        HRESULT hr = D3D11CreateDevice(
            selectedAdapter.Get(), D3D_DRIVER_TYPE_UNKNOWN, nullptr,
            D3D11_CREATE_DEVICE_VIDEO_SUPPORT | D3D11_CREATE_DEVICE_BGRA_SUPPORT,
            levels, 2, D3D11_SDK_VERSION,
            device.GetAddressOf(), &gotLevel, ctx.GetAddressOf());
        if (FAILED(hr)) {
            std::cerr << "D3D11CreateDevice failed\n";
            exitCode = 1;
        } else {
            ComPtr<ID3D10Multithread> mt;
            if (SUCCEEDED(device.As(mt)) && mt) {
                mt->SetMultithreadProtected(TRUE);
            }

            UINT resetToken = 0;
            ComPtr<IMFDXGIDeviceManager> dxgiMgr;
            if (SUCCEEDED(MFCreateDXGIDeviceManager(&resetToken, dxgiMgr.GetAddressOf())) && dxgiMgr) {
                dxgiMgr->ResetDevice(device.Get(), resetToken);
            }

            ComPtr<IDXGIOutput1> output1;
            ComPtr<IDXGIOutputDuplication> dupl;

            auto acquireDupl = [&]() -> bool {
                dupl.Reset();
                if (!output1) return false;
                return SUCCEEDED(output1->DuplicateOutput(device.Get(), dupl.GetAddressOf())) && dupl;
            };

            if (FAILED(selectedOutput.As(output1)) || !acquireDupl()) {
                std::cerr << "DXGI DuplicateOutput failed\n";
                exitCode = 1;
            } else {
                DXGI_OUTDUPL_DESC duplDesc{};
                dupl->GetDesc(&duplDesc);
                const UINT srcW = duplDesc.ModeDesc.Width;
                const UINT srcH = duplDesc.ModeDesc.Height;

                // Aspect-preserving even output dimensions <= cfg.width x cfg.height
                double scale = std::min(1.0, std::min(
                    static_cast<double>(cfg.width) / std::max(1u, srcW),
                    static_cast<double>(cfg.height) / std::max(1u, srcH)));
                int outW = std::max(160, static_cast<int>(srcW * scale) & ~1);
                int outH = std::max(120, static_cast<int>(srcH * scale) & ~1);

                // Create 3-surface VRAM NV12 ring buffer (prevents async encoder tearing/races)
                constexpr int kNv12PoolSize = 3;
                D3D11_TEXTURE2D_DESC nv12Desc{};
                nv12Desc.Width = static_cast<UINT>(outW);
                nv12Desc.Height = static_cast<UINT>(outH);
                nv12Desc.MipLevels = 1;
                nv12Desc.ArraySize = 1;
                nv12Desc.Format = DXGI_FORMAT_NV12;
                nv12Desc.SampleDesc.Count = 1;
                nv12Desc.Usage = D3D11_USAGE_DEFAULT;
                nv12Desc.BindFlags = D3D11_BIND_RENDER_TARGET | D3D11_BIND_SHADER_RESOURCE;
                ComPtr<ID3D11Texture2D> nv12Pool[kNv12PoolSize];
                bool poolOk = true;
                for (int i = 0; i < kNv12PoolSize; ++i) {
                    if (FAILED(device->CreateTexture2D(&nv12Desc, nullptr, nv12Pool[i].GetAddressOf()))) {
                        poolOk = false;
                        break;
                    }
                }
                if (!poolOk) {
                    std::cerr << "Failed to create NV12 texture pool\n";
                    exitCode = 1;
                } else {
                    ComPtr<ID3D11Texture2D> nv12Staging;
                    ComPtr<ID3D11Texture2D> composeTex;
                    ComPtr<ID3D11Texture2D> cursorBoxTex;

                    D3D11_TEXTURE2D_DESC composeDesc{};
                    composeDesc.Width = srcW;
                    composeDesc.Height = srcH;
                    composeDesc.MipLevels = 1;
                    composeDesc.ArraySize = 1;
                    composeDesc.Format = DXGI_FORMAT_B8G8R8A8_UNORM;
                    composeDesc.SampleDesc.Count = 1;
                    composeDesc.Usage = D3D11_USAGE_DEFAULT;
                    composeDesc.BindFlags = D3D11_BIND_RENDER_TARGET | D3D11_BIND_SHADER_RESOURCE;
                    device->CreateTexture2D(&composeDesc, nullptr, composeTex.GetAddressOf());

                    D3D11_TEXTURE2D_DESC boxDesc{};
                    boxDesc.Width = 128;
                    boxDesc.Height = 128;
                    boxDesc.MipLevels = 1;
                    boxDesc.ArraySize = 1;
                    boxDesc.Format = DXGI_FORMAT_B8G8R8A8_UNORM;
                    boxDesc.SampleDesc.Count = 1;
                    boxDesc.Usage = D3D11_USAGE_STAGING;
                    boxDesc.CPUAccessFlags = D3D11_CPU_ACCESS_READ | D3D11_CPU_ACCESS_WRITE;
                    device->CreateTexture2D(&boxDesc, nullptr, cursorBoxTex.GetAddressOf());

                    ComPtr<ID3D11VideoDevice> videoDevice;
                    ComPtr<ID3D11VideoContext> videoCtx;
                    ComPtr<ID3D11VideoProcessorEnumerator> vpEnum;
                    ComPtr<ID3D11VideoProcessor> vp;
                    ComPtr<ID3D11VideoProcessorOutputView> vpOutViews[kNv12PoolSize];

                    D3D11_VIDEO_PROCESSOR_CONTENT_DESC contentDesc{};
                    contentDesc.InputFrameFormat = D3D11_VIDEO_FRAME_FORMAT_PROGRESSIVE;
                    contentDesc.InputFrameRate.Numerator = static_cast<UINT>(cfg.fps);
                    contentDesc.InputFrameRate.Denominator = 1;
                    contentDesc.InputWidth = srcW;
                    contentDesc.InputHeight = srcH;
                    contentDesc.OutputFrameRate.Numerator = static_cast<UINT>(cfg.fps);
                    contentDesc.OutputFrameRate.Denominator = 1;
                    contentDesc.OutputWidth = static_cast<UINT>(outW);
                    contentDesc.OutputHeight = static_cast<UINT>(outH);
                    contentDesc.Usage = D3D11_VIDEO_USAGE_PLAYBACK_NORMAL;

                    D3D11_VIDEO_PROCESSOR_OUTPUT_VIEW_DESC ovDesc{};
                    ovDesc.ViewDimension = D3D11_VPOV_DIMENSION_TEXTURE2D;

                    bool vpOk = SUCCEEDED(device.As(videoDevice)) &&
                        SUCCEEDED(ctx.As(videoCtx)) &&
                        SUCCEEDED(videoDevice->CreateVideoProcessorEnumerator(&contentDesc, vpEnum.GetAddressOf())) &&
                        SUCCEEDED(videoDevice->CreateVideoProcessor(vpEnum.Get(), 0, vp.GetAddressOf()));
                    if (vpOk) {
                        for (int i = 0; i < kNv12PoolSize; ++i) {
                            if (FAILED(videoDevice->CreateVideoProcessorOutputView(nv12Pool[i].Get(), vpEnum.Get(), &ovDesc, vpOutViews[i].GetAddressOf()))) {
                                vpOk = false;
                                break;
                            }
                        }
                    }

                    if (!vpOk) {
                        std::cerr << "ID3D11VideoProcessor init failed\n";
                        exitCode = 1;
                    } else {
                        EncoderState enc;
                        if (!initH264Encoder(cfg, outW, outH, dxgiMgr.Get(), enc)) {
                            std::cerr << "Media Foundation H.264 encoder init failed\n";
                            exitCode = 1;
                        } else {
                            if (!enc.useD3dInput) {
                                D3D11_TEXTURE2D_DESC stDesc = nv12Desc;
                                stDesc.Usage = D3D11_USAGE_STAGING;
                                stDesc.BindFlags = 0;
                                stDesc.CPUAccessFlags = D3D11_CPU_ACCESS_READ;
                                device->CreateTexture2D(&stDesc, nullptr, nv12Staging.GetAddressOf());
                            }

                            auto encodeNv12At = [&](int poolIdx, uint64_t nowMs) -> bool {
                                ID3D11Texture2D* targetTex = nv12Pool[poolIdx].Get();
                                ComPtr<IMFSample> sample;
                                if (FAILED(MFCreateSample(sample.GetAddressOf()))) return true;
                                ComPtr<IMFMediaBuffer> mbuf;
                                if (enc.useD3dInput) {
                                    if (FAILED(MFCreateDXGISurfaceBuffer(__uuidof(ID3D11Texture2D), targetTex, 0, FALSE, mbuf.GetAddressOf()))) {
                                        return true;
                                    }
                                    ComPtr<IMF2DBuffer> b2d;
                                    DWORD maxLen = 0;
                                    if (SUCCEEDED(mbuf.As(b2d)) && b2d && SUCCEEDED(b2d->GetContiguousLength(&maxLen))) {
                                        mbuf->SetCurrentLength(maxLen);
                                    }
                                } else if (nv12Staging) {
                                    ctx->CopyResource(nv12Staging.Get(), targetTex);
                                    D3D11_MAPPED_SUBRESOURCE mapped{};
                                    if (FAILED(ctx->Map(nv12Staging.Get(), 0, D3D11_MAP_READ, 0, &mapped))) return true;
                                    const DWORD ySize = static_cast<DWORD>(outW * outH);
                                    const DWORD uvSize = ySize / 2;
                                    if (SUCCEEDED(MFCreateMemoryBuffer(ySize + uvSize, mbuf.GetAddressOf()))) {
                                        BYTE* dst = nullptr;
                                        if (SUCCEEDED(mbuf->Lock(&dst, nullptr, nullptr)) && dst) {
                                            const uint8_t* src = static_cast<const uint8_t*>(mapped.pData);
                                            for (int r = 0; r < outH; ++r) {
                                                std::memcpy(dst + static_cast<size_t>(r) * outW, src + static_cast<size_t>(r) * mapped.RowPitch, static_cast<size_t>(outW));
                                            }
                                            const uint8_t* srcUv = src + static_cast<size_t>(outH) * mapped.RowPitch;
                                            uint8_t* dstUv = dst + ySize;
                                            for (int r = 0; r < outH / 2; ++r) {
                                                std::memcpy(dstUv + static_cast<size_t>(r) * outW, srcUv + static_cast<size_t>(r) * mapped.RowPitch, static_cast<size_t>(outW));
                                            }
                                            mbuf->Unlock();
                                            mbuf->SetCurrentLength(ySize + uvSize);
                                        }
                                    }
                                    ctx->Unmap(nv12Staging.Get(), 0);
                                }
                                if (!mbuf) return true;
                                sample->AddBuffer(mbuf.Get());
                                sample->SetSampleTime(static_cast<LONGLONG>(nowMs) * 10000LL);
                                sample->SetSampleDuration(10'000'000LL / cfg.fps);
                                return submitSampleToMft(enc, sample.Get());
                            };

                            CursorShapeCache cursor;
                            bool haveFrame = false;
                            int nextPoolIdx = 0;
                            int lastPoolIdx = 0;
                            int frameIntervalMs = std::max(1, 1000 / cfg.fps);
                            while (!g_quit.load()) {
                                if (!dupl) {
                                    if (!acquireDupl()) {
                                        Sleep(50);
                                        continue;
                                    }
                                }
                                ComPtr<IDXGIResource> desktopRes;
                                DXGI_OUTDUPL_FRAME_INFO frameInfo{};
                                hr = dupl->AcquireNextFrame(static_cast<UINT>(frameIntervalMs), &frameInfo, desktopRes.GetAddressOf());
                                if (hr == DXGI_ERROR_ACCESS_LOST) {
                                    dupl.Reset();
                                    Sleep(20);
                                    continue;
                                }
                                if (hr == DXGI_ERROR_WAIT_TIMEOUT) {
                                    if (haveFrame && g_forceIdr.load()) {
                                        if (!enc.codecApi) {
                                            g_forceIdr.exchange(false);
                                        } else {
                                            const uint64_t nowMs = currentSteadyMs();
                                            const ForcedIdrDecision decision =
                                                evaluatePendingForcedIdr(true, nowMs, enc.lastForcedIdrMs, enc.hasForcedIdr);
                                            if (decision.trigger) {
                                                if (!encodeNv12At(lastPoolIdx, nowMs)) break;
                                            }
                                        }
                                    }
                                    continue;
                                }
                                if (FAILED(hr) || !desktopRes) {
                                    Sleep(10);
                                    continue;
                                }

                                if (frameInfo.PointerShapeBufferSize > 0) {
                                    cursor.data.resize(frameInfo.PointerShapeBufferSize);
                                    UINT req = 0;
                                    if (SUCCEEDED(dupl->GetFramePointerShape(
                                            frameInfo.PointerShapeBufferSize,
                                            cursor.data.data(),
                                            &req,
                                            &cursor.info))) {
                                        cursor.valid = true;
                                    }
                                }

                                ComPtr<ID3D11Texture2D> desktopTex;
                                if (SUCCEEDED(desktopRes.As(desktopTex)) && desktopTex) {
                                    ID3D11Texture2D* vpSrc = desktopTex.Get();
                                    if (g_drawMouse.load() != 0 && frameInfo.PointerPosition.Visible && cursor.valid && composeTex && cursorBoxTex) {
                                        ctx->CopyResource(composeTex.Get(), desktopTex.Get());
                                        int px = frameInfo.PointerPosition.Position.x;
                                        int py = frameInfo.PointerPosition.Position.y;
                                        int cw = static_cast<int>(cursor.info.Width);
                                        int ch = cursor.info.Type == DXGI_OUTDUPL_POINTER_SHAPE_TYPE_MONOCHROME
                                            ? static_cast<int>(cursor.info.Height / 2)
                                            : static_cast<int>(cursor.info.Height);
                                        int x0 = std::max(0, px);
                                        int y0 = std::max(0, py);
                                        int x1 = std::min(static_cast<int>(srcW), px + cw);
                                        int y1 = std::min(static_cast<int>(srcH), py + ch);
                                        int bw = std::min(128, x1 - x0);
                                        int bh = std::min(128, y1 - y0);
                                        if (bw > 0 && bh > 0) {
                                            D3D11_BOX srcBox{
                                                static_cast<UINT>(x0), static_cast<UINT>(y0), 0,
                                                static_cast<UINT>(x0 + bw), static_cast<UINT>(y0 + bh), 1
                                            };
                                            ctx->CopySubresourceRegion(cursorBoxTex.Get(), 0, 0, 0, 0, composeTex.Get(), 0, &srcBox);
                                            D3D11_MAPPED_SUBRESOURCE mapped{};
                                            if (SUCCEEDED(ctx->Map(cursorBoxTex.Get(), 0, D3D11_MAP_READ_WRITE, 0, &mapped))) {
                                                blendCursorOntoBgra(
                                                    static_cast<uint8_t*>(mapped.pData),
                                                    mapped.RowPitch,
                                                    bw, bh,
                                                    x0 - px, y0 - py,
                                                    cursor);
                                                ctx->Unmap(cursorBoxTex.Get(), 0);
                                                D3D11_BOX boxDst{0, 0, 0, static_cast<UINT>(bw), static_cast<UINT>(bh), 1};
                                                ctx->CopySubresourceRegion(composeTex.Get(), 0, static_cast<UINT>(x0), static_cast<UINT>(y0), 0, cursorBoxTex.Get(), 0, &boxDst);
                                            }
                                        }
                                        vpSrc = composeTex.Get();
                                    }

                                    D3D11_VIDEO_PROCESSOR_INPUT_VIEW_DESC ivDesc{};
                                    ivDesc.ViewDimension = D3D11_VPIV_DIMENSION_TEXTURE2D;
                                    ComPtr<ID3D11VideoProcessorInputView> vpInView;
                                    if (SUCCEEDED(videoDevice->CreateVideoProcessorInputView(vpSrc, vpEnum.Get(), &ivDesc, vpInView.GetAddressOf()))) {
                                        D3D11_VIDEO_PROCESSOR_STREAM st{};
                                        st.Enable = TRUE;
                                        st.pInputSurface = vpInView.Get();
                                        videoCtx->VideoProcessorBlt(vp.Get(), vpOutViews[nextPoolIdx].Get(), 0, 1, &st);
                                        lastPoolIdx = nextPoolIdx;
                                        nextPoolIdx = (nextPoolIdx + 1) % kNv12PoolSize;
                                        haveFrame = true;
                                    }
                                }

                                dupl->ReleaseFrame();
                                if (haveFrame) {
                                    if (!encodeNv12At(lastPoolIdx, currentSteadyMs())) break;
                                }
                            }
                            enc.mft->ProcessMessage(MFT_MESSAGE_NOTIFY_END_OF_STREAM, 0);
                        }
                    }
                }
            }
        }
    }

    g_quit.store(true);
    {
        ScopedLock lock(g_sendLock);
        if (g_sock != INVALID_SOCKET) {
            closesocket(g_sock);
            g_sock = INVALID_SOCKET;
        }
    }
    if (audioThread) {
        WaitForSingleObject(audioThread, 500);
        CloseHandle(audioThread);
    }
    if (stdinThread) {
        CloseHandle(stdinThread);
    }
    MFShutdown();
    selectedOutput.Reset();
    selectedAdapter.Reset();
    if (SUCCEEDED(coHr)) CoUninitialize();
    WSACleanup();
    return exitCode;
}
