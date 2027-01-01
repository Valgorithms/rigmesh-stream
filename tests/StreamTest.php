<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\PeerTrustTier;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Stream\AdaptiveBitrateController;
use Valgorithms\Rigmesh\Stream\Capture\FfmpegCaptureEncoder;
use Valgorithms\Rigmesh\Stream\Capture\NativeCaptureProbe;
use Valgorithms\Rigmesh\Stream\Capture\SyntheticCaptureEncoder;
use Valgorithms\Rigmesh\Stream\Model\EncodedFrame;
use Valgorithms\Rigmesh\Stream\Model\MediaTrack;
use Valgorithms\Rigmesh\Stream\Model\ReceiverFeedback;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;
use Valgorithms\Rigmesh\Stream\Model\StreamSessionDescriptor;
use Valgorithms\Rigmesh\Stream\Packet\FrameReassembler;
use Valgorithms\Rigmesh\Stream\Packet\MediaPacketCodec;
use Valgorithms\Rigmesh\Stream\StreamClient;
use Valgorithms\Rigmesh\Stream\StreamServer;
use Valgorithms\Rigmesh\Transport\TcpTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\BlindRelayServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayedTransportClient;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportClient;

final class StreamTest extends TestCase
{
    public function testProfilesSafeSummaryFragmentationOutOfOrderReassemblyAndTamperCheck(): void
    {
        $presets = StreamProfile::presets();
        self::assertArrayHasKey('1080p60_high', $presets);
        self::assertArrayHasKey('720p60_wan', $presets);
        self::assertArrayHasKey('480p30_constrained', $presets);
        self::assertSame($presets['720p60_wan']->toArray(), StreamProfile::fromArray($presets['720p60_wan']->toArray())->toArray());

        $payload = str_repeat('SECRET_VIDEO_BYTE_', 200);
        $idr = new EncodedFrame(MediaTrack::Video, 1, 1000, true, 'h265', $payload, 1280, 720);
        $safe = $idr->toSafeSummaryArray();
        self::assertSame(strlen($payload), $safe['payload_bytes']);
        self::assertStringNotContainsString('SECRET_VIDEO_BYTE_', (string) json_encode($safe));

        $packets = MediaPacketCodec::fragment($idr, 1170);
        self::assertGreaterThanOrEqual(4, count($packets));
        foreach ($packets as $pkt) {
            self::assertLessThanOrEqual(1200, strlen($pkt));
        }

        // Reassemble strictly in reverse order
        $reassembler = new FrameReassembler();
        $completed = null;
        foreach (array_reverse($packets) as $pkt) {
            $res = $reassembler->ingest($pkt, 'h265', 'opus');
            if ($res !== null) {
                $completed = $res;
            }
        }
        self::assertInstanceOf(EncodedFrame::class, $completed);
        self::assertTrue($completed->isKeyframe);
        self::assertSame($payload, $completed->payload);

        // Simulate dropped frame 2 -> completing frame 3 signals IDR recovery
        $p2 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 2, 2000, false, 'h265', 'frame2-body-0123456789'), 16);
        $p3 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 3, 3000, false, 'h265', 'frame3-ok'), 1170);
        self::assertNull($reassembler->ingest($p2[0]));
        $f3 = $reassembler->ingest($p3[0]);
        self::assertInstanceOf(EncodedFrame::class, $f3);
        self::assertTrue($reassembler->needsIdrRecovery());
        self::assertGreaterThanOrEqual(1, $reassembler->droppedVideoFrames());

        // CRC-16 tamper rejected
        $tampered = $packets[0];
        $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 0xFF);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CRC-16');
        MediaPacketCodec::decode($tampered);
    }

    public function testFrameReassemblerIgnoresDuplicateCompletedFrameAndDoesNotDoubleCountDrops(): void
    {
        $reassembler = new FrameReassembler(maxBufferedFrames: 4);

        // Complete frame 1 (multi-fragment)
        $f1Packets = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 1, 1000, true, 'h265', str_repeat('frame1-complete-', 3)), 16);
        self::assertGreaterThan(1, count($f1Packets));
        $done1 = null;
        foreach ($f1Packets as $p) {
            $res = $reassembler->ingest($p);
            if ($res !== null) {
                $done1 = $res;
            }
        }
        self::assertInstanceOf(EncodedFrame::class, $done1);
        self::assertSame(0, $reassembler->droppedVideoFrames());
        self::assertFalse($reassembler->needsIdrRecovery());

        // Late duplicate fragment of already-completed frame 1 must NOT create a zombie buffer
        self::assertNull($reassembler->ingest($f1Packets[0]));

        // Frames 2 and 3 complete cleanly without false drop or false IDR recovery from frame 1's duplicate
        $f2 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 2, 2000, false, 'h265', 'f2'), 1170);
        $f3 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 3, 3000, false, 'h265', 'f3'), 1170);
        self::assertInstanceOf(EncodedFrame::class, $reassembler->ingest($f2[0]));
        self::assertInstanceOf(EncodedFrame::class, $reassembler->ingest($f3[0]));
        self::assertSame(0, $reassembler->droppedVideoFrames());
        self::assertFalse($reassembler->needsIdrRecovery());

        // Partial frame 4 followed by partial frame 6 evicts frame 4 once; completing frame 6 must NOT double-count frame 4!
        $f4 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 4, 4000, false, 'h265', str_repeat('partial-frame-4-', 3)), 16);
        $f6 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 6, 6000, false, 'h265', str_repeat('complete-frame6-', 3)), 16);
        self::assertNull($reassembler->ingest($f4[0]));
        $done6 = null;
        foreach ($f6 as $p) {
            $res = $reassembler->ingest($p);
            if ($res !== null) {
                $done6 = $res;
            }
        }
        self::assertInstanceOf(EncodedFrame::class, $done6);
        // Exactly 2 frames missed between 3 and 6 (frame 4 and frame 5), NOT 3!
        self::assertSame(2, $reassembler->droppedVideoFrames());
        self::assertTrue($reassembler->needsIdrRecovery());
    }

    public function testAdaptiveBitrateControllerStepsDownRecoversAndRespectsCeiling(): void
    {
        $abr = new AdaptiveBitrateController();
        $profile = StreamProfile::presets()['1080p60_balanced']; // 15_000 kbps

        // Severe loss clamps 15_000 -> hardCap 12_000, then drops 35% -> 7_800 kbps -> steps down to 720p60 + requests IDR
        $r1 = $abr->evaluate($profile, new ReceiverFeedback('s1', 10, 140.0, 20.0, 6.0, 7.0), hardCapKbps: 12_000);
        self::assertSame(7_800, $r1['profile']->bitrateKbps);
        self::assertSame(1280, $r1['profile']->width);
        self::assertSame(60, $r1['profile']->fps);
        self::assertTrue($r1['request_idr']);

        // Second severe drop -> 5_070 kbps -> steps to 720p30
        $r2 = $abr->evaluate($r1['profile'], new ReceiverFeedback('s1', 20, 150.0, 22.0, 7.0, 5.0), hardCapKbps: 12_000);
        self::assertSame(5_070, $r2['profile']->bitrateKbps);
        self::assertSame(30, $r2['profile']->fps);
        self::assertTrue($r2['request_idr']);

        // Two healthy samples trigger +10% recovery clamped to hardCapKbps
        $h1 = $abr->evaluate($profile, new ReceiverFeedback('s1', 40, 18.0, 2.0, 0.1, 20.0), hardCapKbps: 15_500);
        self::assertSame('healthy_probe', $h1['action']);
        $h2 = $abr->evaluate($h1['profile'], new ReceiverFeedback('s1', 41, 18.0, 2.0, 0.1, 20.0), hardCapKbps: 15_500);
        self::assertSame(15_500, $h2['profile']->bitrateKbps);
    }

    public function testReceiverFeedbackFromArrayLossFallbackPrecedenceAndClamping(): void
    {
        // Primary packet_loss_percent used directly
        $primary = ReceiverFeedback::fromArray([
            'session_id' => 's-primary',
            'last_received_frame_id' => 12,
            'rtt_ms' => 30.0,
            'jitter_ms' => 2.5,
            'packet_loss_percent' => 3.5,
            'estimated_receive_mbps' => 12.0,
            'request_idr' => true,
        ]);
        self::assertSame(3.5, $primary->packetLossPercent);
        self::assertTrue($primary->requestIdr);

        // Fallback to loss_ratio * 100 when packet_loss_percent is absent
        $fallbackAbsent = ReceiverFeedback::fromArray([
            'session_id' => 's-fallback-absent',
            'loss_ratio' => 0.06,
        ]);
        self::assertEqualsWithDelta(6.0, $fallbackAbsent->packetLossPercent, 1e-9);

        // Fallback to loss_ratio * 100 when packet_loss_percent is null
        $fallbackNull = ReceiverFeedback::fromArray([
            'session_id' => 's-fallback-null',
            'packet_loss_percent' => null,
            'loss_ratio' => 0.025,
        ]);
        self::assertEqualsWithDelta(2.5, $fallbackNull->packetLossPercent, 1e-9);

        // Primary takes precedence even when packet_loss_percent is 0.0
        $precedence = ReceiverFeedback::fromArray([
            'session_id' => 's-precedence',
            'packet_loss_percent' => 0.0,
            'loss_ratio' => 0.5,
        ]);
        self::assertSame(0.0, $precedence->packetLossPercent);

        // Neither field present defaults to 0.0
        $defaultZero = ReceiverFeedback::fromArray(['session_id' => 's-empty']);
        self::assertSame(0.0, $defaultZero->packetLossPercent);

        // Clamping for packet_loss_percent and loss_ratio out of bounds
        self::assertSame(0.0, ReceiverFeedback::fromArray(['packet_loss_percent' => -5.0])->packetLossPercent);
        self::assertSame(100.0, ReceiverFeedback::fromArray(['packet_loss_percent' => 125.0])->packetLossPercent);
        self::assertSame(0.0, ReceiverFeedback::fromArray(['loss_ratio' => -0.2])->packetLossPercent);
        self::assertSame(100.0, ReceiverFeedback::fromArray(['loss_ratio' => 1.5])->packetLossPercent);

        // End-to-end ABR reaction with legacy loss_ratio payload
        $abr = new AdaptiveBitrateController();
        $profile = StreamProfile::presets()['1080p60_balanced'];
        $res = $abr->evaluate($profile, $fallbackAbsent, hardCapKbps: 12_000);
        self::assertSame(7_800, $res['profile']->bitrateKbps);
        self::assertSame('severe_drop_tier_down', $res['action']);
        self::assertTrue($res['request_idr']);
    }

    public function testNativeCaptureProbeAndCrossOsFfmpegCommandBuilder(): void
    {
        $winProbe = NativeCaptureProbe::parseFfmpegEncoders(" V..... hevc_nvenc\n V..... h264_amf\n V..... h264_qsv\n A..... libopus\n", OsEnvironment::Windows);
        self::assertTrue($winProbe['ffmpeg_available']);
        self::assertContains('hevc_nvenc', $winProbe['video_encoders']);
        self::assertContains('libopus', $winProbe['audio_encoders']);
        self::assertSame('untested', $winProbe['runtime_provenance']);
        self::assertSame(['ddagrab', 'gdigrab'], $winProbe['capture_sources']);

        $linProbe = NativeCaptureProbe::parseFfmpegEncoders(" V..... hevc_vaapi\n V..... libx264\n", OsEnvironment::LinuxNative);
        self::assertContains('hevc_vaapi', $linProbe['video_encoders']);
        self::assertSame(['pipewire', 'x11grab'], $linProbe['capture_sources']);

        $winCmd = FfmpegCaptureEncoder::buildCommand(StreamProfile::presets()['720p60_wan'], OsEnvironment::Windows, 'hevc_nvenc', 'ddagrab');
        self::assertContains('hevc_nvenc', $winCmd);
        self::assertContains('ull', $winCmd);
        $linCmd = FfmpegCaptureEncoder::buildCommand(StreamProfile::presets()['720p60_wan'], OsEnvironment::LinuxNative, 'hevc_vaapi', 'x11grab');
        self::assertContains('x11grab', $linCmd);
        self::assertContains('CBR', $linCmd);
    }

    public function testStreamServerClientLanWanUdpFragmentsRelayZeroPlaintextAndRevocation(): void
    {
        $loop = new StreamSelectLoop();
        $hostId = DeviceIdentity::generate();
        $guestId = DeviceIdentity::generate();

        $hostTrust = new TrustStore();
        $hostTrust->trust(
            $guestId->publicKey,
            'guest',
            [CapabilityScope::StreamView],
            PeerTrustTier::TimeBoxedGuest,
            allowedApplications: ['demo-game'],
        );
        $guestTrust = new TrustStore();
        $guestTrust->trust($hostId->publicKey, 'host', [CapabilityScope::StreamView]);

        $encoder = new SyntheticCaptureEncoder();

        // Default-closed checks
        $closed = new StreamServer($encoder, SharePolicy::localOnly(), $hostTrust);
        try {
            $closed->listenTcp($hostId, '127.0.0.1:0', $loop);
            self::fail('Expected default-closed TCP rejection.');
        } catch (RuntimeException) {
            self::assertTrue(true);
        }

        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [CapabilityScope::StreamView],
            wanEnabled: true,
            allowGuestSharing: true,
            maxConcurrentGuests: 1,
            maxWanBitrateKbps: 12_000,
            allowedGuestApplications: ['demo-game'],
        );

        $server = new StreamServer($encoder, $policy, $hostTrust, OsEnvironment::LinuxNative);
        $tcpAddr = $server->listenTcp($hostId, '127.0.0.1:0', $loop);
        $udpAddr = $server->listenUdp($hostId, '127.0.0.1:0', $loop);

        $observedOpaque = [];
        $relay = new BlindRelayServer(null, $loop, null, static function (string $f, string $t, string $opaque) use (&$observedOpaque): void {
            $observedOpaque[] = $opaque;
        });
        $relayUri = $relay->listen('127.0.0.1:0');

        $tcpClient = new StreamClient(new TcpTransportClient($tcpAddr, $guestId, $guestTrust, 3.0, $loop));
        $udpTransport = new UdpTransportClient($udpAddr, $guestId, $guestTrust, 3.0, $loop);
        $udpClient = new StreamClient($udpTransport);
        $relayClient = new StreamClient(new RelayedTransportClient($relayUri, $hostId->peerId, $guestId, $guestTrust, 3.0, $loop));

        $tcpSession = null;
        $tcpVideo = null;
        $tcpAudio = null;
        $abrRes = null;
        $deniedErr = null;
        $udpFrames = [];
        $pushedFrags = 0;
        $pushedAfterRevoke = -1;
        $relayFrame = null;

        $udpClient->onFrame(static function (EncodedFrame $f) use (&$udpFrames): void {
            $udpFrames[] = $f;
        });

        $server->connectRelay($relayUri, $hostId, [], $loop)->then(static function () use (
            $tcpClient,
            $udpClient,
            $relayClient,
            $server,
            $hostTrust,
            $guestId,
            $loop,
            &$tcpSession,
            &$tcpVideo,
            &$tcpAudio,
            &$abrRes,
            &$deniedErr,
            &$pushedFrags,
            &$pushedAfterRevoke,
            &$relayFrame
        ): void {
            // LAN TCP: open clamped session, pull IDR + Opus, ABR feedback, and deny disallowed app
            $tcpClient->openSession('demo-game', StreamProfile::presets()['1080p60_high'])->then(static function (StreamSessionDescriptor $s) use ($tcpClient, &$tcpSession, &$tcpVideo, &$tcpAudio, &$abrRes): void {
                $tcpSession = $s;
                $tcpClient->pullFrame($s->sessionId, MediaTrack::Video)->then(static function (EncodedFrame $f) use (&$tcpVideo): void {
                    $tcpVideo = $f;
                });
                $tcpClient->pullFrame($s->sessionId, MediaTrack::Audio)->then(static function (EncodedFrame $f) use (&$tcpAudio): void {
                    $tcpAudio = $f;
                });
                $tcpClient->sendFeedback(new ReceiverFeedback($s->sessionId, 1, 140.0, 20.0, 6.0, 5.0))->then(static function (array $r) use (&$abrRes): void {
                    $abrRes = $r;
                });
            });

            $tcpClient->openSession('forbidden-app')->then(null, static function (\Throwable $e) use (&$deniedErr): void {
                $deniedErr = $e->getMessage();
            });

            // WAN blind relay pull
            $relayClient->openSession('demo-game')->then(static function (StreamSessionDescriptor $rs) use ($relayClient, &$relayFrame): void {
                $relayClient->pullFrame($rs->sessionId, MediaTrack::Video)->then(static function (EncodedFrame $rf) use (&$relayFrame): void {
                    $relayFrame = $rf;
                });
            });

            // WAN direct UDP: open session, push multi-fragment IDR keyframe, then revoke and ensure 0 pushed
            $udpClient->openSession('demo-game')->then(static function (StreamSessionDescriptor $us) use ($server, $hostTrust, $guestId, $loop, &$pushedFrags, &$pushedAfterRevoke): void {
                $pushedFrags = $server->pushNextVideoFrameToUdp($us->sessionId);
                $loop->addTimer(0.15, static function () use ($server, $hostTrust, $guestId, $us, &$pushedAfterRevoke): void {
                    $hostTrust->revoke($guestId->peerId);
                    $pushedAfterRevoke = $server->pushNextVideoFrameToUdp($us->sessionId);
                });
            });
        });

        $loop->addTimer(0.65, static function () use ($udpTransport, $server, $relay, $loop): void {
            $udpTransport->close();
            $server->close();
            $relay->close();
            $loop->stop();
        });
        $loop->run();

        self::assertInstanceOf(StreamSessionDescriptor::class, $tcpSession);
        self::assertSame(12_000, $tcpSession->profile->bitrateKbps);
        self::assertInstanceOf(EncodedFrame::class, $tcpVideo);
        self::assertTrue($tcpVideo->isKeyframe);
        self::assertInstanceOf(EncodedFrame::class, $tcpAudio);
        self::assertSame('opus', $tcpAudio->codec);
        self::assertIsArray($abrRes);
        self::assertSame(7_800, $abrRes['session']['profile']['bitrate_kbps']);
        self::assertIsString($deniedErr);
        self::assertStringContainsString('not allowlisted', $deniedErr);

        self::assertGreaterThanOrEqual(3, $pushedFrags);
        self::assertCount(1, $udpFrames);
        self::assertTrue($udpFrames[0]->isKeyframe);
        self::assertSame(3200, strlen($udpFrames[0]->payload));
        self::assertSame(0, $pushedAfterRevoke);

        self::assertInstanceOf(EncodedFrame::class, $relayFrame);
        self::assertStringStartsWith('IDR:', $relayFrame->payload);
        self::assertNotEmpty($observedOpaque);
        foreach ($observedOpaque as $blob) {
            self::assertStringNotContainsString('IDR:', $blob);
            self::assertStringNotContainsString('KKKKKKKK', $blob);
        }
    }

    public function testCrc16CcittLookupTableMatchesReferenceBitwiseImplementation(): void
    {
        self::assertSame(0xFFFF, MediaPacketCodec::crc16Ccitt(''));
        self::assertSame(0x29B1, MediaPacketCodec::crc16Ccitt('123456789'));

        $sample = random_bytes(4096);
        $expected = 0xFFFF;
        $len = strlen($sample);
        for ($i = 0; $i < $len; $i++) {
            $expected ^= ord($sample[$i]) << 8;
            for ($b = 0; $b < 8; $b++) {
                $expected = (($expected & 0x8000) !== 0)
                    ? ((($expected << 1) ^ 0x1021) & 0xFFFF)
                    : (($expected << 1) & 0xFFFF);
            }
        }
        self::assertSame($expected, MediaPacketCodec::crc16Ccitt($sample));
    }

    public function testAeadSkipCrcFlagBypassesInnerCrcWhileDefaultRemainsChecked(): void
    {
        $payload = random_bytes(3500);
        $frame = new EncodedFrame(MediaTrack::Video, 9, 5555, true, 'h264', $payload, 1920, 1080);

        $skipPackets = MediaPacketCodec::fragment($frame, 1400, skipCrc: true);
        self::assertCount(3, $skipPackets);
        $reassembler = new FrameReassembler();
        $completed = null;
        foreach ($skipPackets as $pkt) {
            self::assertLessThanOrEqual(1430, strlen($pkt));
            $flags = ord($pkt[6]);
            self::assertSame(MediaPacketCodec::FLAG_AEAD_AUTHENTICATED, $flags & MediaPacketCodec::FLAG_AEAD_AUTHENTICATED);
            self::assertSame("\x00\x00", substr($pkt, 28, 2));
            $decoded = MediaPacketCodec::decode($pkt);
            self::assertTrue($decoded['is_keyframe']);
            $res = $reassembler->ingest($pkt, 'h264');
            if ($res !== null) {
                $completed = $res;
            }
        }
        self::assertInstanceOf(EncodedFrame::class, $completed);
        self::assertSame($payload, $completed->payload);

        $checkedPackets = MediaPacketCodec::fragment($frame, 1170, skipCrc: false);
        self::assertSame(0, ord($checkedPackets[0][6]) & MediaPacketCodec::FLAG_AEAD_AUTHENTICATED);
        $bad = $checkedPackets[0];
        $bad[strlen($bad) - 1] = chr(ord($bad[strlen($bad) - 1]) ^ 0x01);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CRC-16');
        MediaPacketCodec::decode($bad);
    }

    public function testReassemblerOutOfOrderIntKeyAndImplodeAndFilterProbe(): void
    {
        $payload = random_bytes(6000);
        $frame = new EncodedFrame(MediaTrack::Video, 7, 123456, true, 'h264', $payload, 1920, 1080);
        $packets = MediaPacketCodec::fragment($frame, 1170, skipCrc: true);
        self::assertGreaterThan(3, count($packets));

        // Feed fragments in reverse order to validate ksort + implode assembly
        $reasm = new FrameReassembler();
        $out = null;
        foreach (array_reverse($packets) as $pkt) {
            $res = $reasm->ingest($pkt, 'h264');
            if ($res !== null) {
                $out = $res;
            }
        }
        self::assertInstanceOf(EncodedFrame::class, $out);
        self::assertSame($payload, $out->payload);
        self::assertSame(7, $out->frameId);

        // Single-fragment fast path
        $single = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Audio, 3, 2000, false, 'opus', 'abc123'), 1170, skipCrc: true);
        self::assertCount(1, $single);
        $audioOut = $reasm->ingest($single[0], 'h264', 'opus');
        self::assertInstanceOf(EncodedFrame::class, $audioOut);
        self::assertSame('abc123', $audioOut->payload);

        $sample = " ... ddagrab   ->V  DXGI\n ... hwmap   V->V\n ... scale_cuda  V->V\n ... libx264\n";
        self::assertSame(['ddagrab', 'hwmap', 'scale_cuda'], NativeCaptureProbe::parseFfmpegFilters($sample));
    }

    public function testStreamClientOnIdrNeededFiresOnFrameGap(): void
    {
        $loop = new StreamSelectLoop();
        $serverId = DeviceIdentity::generate();
        $clientId = DeviceIdentity::generate();
        $serverTrust = new TrustStore();
        $serverTrust->trust($clientId->publicKey, 'client', [CapabilityScope::StreamView]);
        $clientTrust = new TrustStore();
        $clientTrust->trust($serverId->publicKey, 'server', [CapabilityScope::StreamView]);

        $sentTokens = null;
        $udpServer = new \Valgorithms\Rigmesh\Transport\Wan\UdpTransportServer(
            identity: $serverId,
            trustStore: $serverTrust,
            handler: static function (\Valgorithms\Rigmesh\Protocol\Framing\Frame $f) use (&$udpServer, &$sentTokens): \Valgorithms\Rigmesh\Protocol\Framing\Frame {
                if (($f->header['op'] ?? '') === 'trigger_gap' && $udpServer !== null) {
                    $tok = $udpServer->currentRequestSessionToken();
                    $sentTokens = $tok;
                    if ($tok !== null) {
                        $f1 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 1, 1000, true, 'h264', 'frame1'), 1170, skipCrc: true)[0];
                        // Deliberately skip frame 2 to simulate loss
                        $f3 = MediaPacketCodec::fragment(new EncodedFrame(MediaTrack::Video, 3, 3000, false, 'h264', 'frame3'), 1170, skipCrc: true)[0];
                        $udpServer->sendDatagrams($tok, [$f1, $f3]);
                    }
                }

                return new \Valgorithms\Rigmesh\Protocol\Framing\Frame(['ok' => true]);
            },
            loop: $loop,
        );
        $addr = $udpServer->listen('127.0.0.1:0');
        $udpClient = new UdpTransportClient($addr, $clientId, $clientTrust, 2.0, $loop);
        $streamClient = new StreamClient($udpClient);

        $idrCount = 0;
        $streamClient->onIdrNeeded(static function () use (&$idrCount, $streamClient, $loop): void {
            $idrCount++;
            $streamClient->reassembler()->consumeIdrRecoveryFlag();
            $loop->addTimer(0.05, static fn () => $loop->stop());
        });

        $loop->addTimer(2.0, static fn () => $loop->stop());
        $udpClient->sendFrame(new \Valgorithms\Rigmesh\Protocol\Framing\Frame(['op' => 'trigger_gap']));
        $loop->run();
        $udpClient->close();
        $udpServer->close();

        self::assertSame(1, $idrCount);
    }
}
