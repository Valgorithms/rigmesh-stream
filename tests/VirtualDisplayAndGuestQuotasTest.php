<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\PeerTrustTier;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Stream\Capture\SyntheticCaptureEncoder;
use Valgorithms\Rigmesh\Stream\Capture\VirtualDisplayDetector;
use Valgorithms\Rigmesh\Stream\Model\ReceiverFeedback;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;
use Valgorithms\Rigmesh\Stream\Policy\GuestStreamQuotaEnforcer;
use Valgorithms\Rigmesh\Stream\StreamServer;

final class VirtualDisplayAndGuestQuotasTest extends TestCase
{
    public function testVirtualDisplayDetectionAcrossDescriptorsPowerShellXrandrAndDrmCrlf(): void
    {
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('Microsoft Indirect Display'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('IddSampleDriver'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('Idd_Sample_Driver'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('Parsec Virtual Display Adapter'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('Sunshine Virtual Monitor'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('vkms'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('xf86-video-dummy'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('Virtual-1'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('USBMMIDD'));
        self::assertTrue(VirtualDisplayDetector::matchesVirtualPattern('MttVDD'));

        self::assertFalse(VirtualDisplayDetector::matchesVirtualPattern('NVIDIA GeForce RTX 4090'));
        self::assertFalse(VirtualDisplayDetector::matchesVirtualPattern('AMD Radeon RX 7900 XTX'));
        self::assertFalse(VirtualDisplayDetector::matchesVirtualPattern('Microsoft Basic Render Driver'));
        self::assertFalse(VirtualDisplayDetector::matchesVirtualPattern('Hidden Monitor'));
        self::assertFalse(VirtualDisplayDetector::matchesVirtualPattern('Middle Display'));
        self::assertFalse(VirtualDisplayDetector::matchesVirtualPattern('DP-1'));

        self::assertTrue(VirtualDisplayDetector::isVirtualDescriptor(['name' => 'Display 2', 'is_virtual' => true]));
        self::assertFalse(VirtualDisplayDetector::isVirtualDescriptor(['name' => 'Virtual Display', 'is_virtual' => false]));

        // PowerShell/CIM JSON array with BOM + CRLF + HardwareID array
        $psArrayJson = "\xEF\xBB\xBF[\r\n"
            . "  {\"Name\": \"RTX GPU\", \"PNPDeviceID\": \"PCI\\\\VEN_10DE&DEV_0001\", \"Index\": 0},\r\n"
            . "  {\"FriendlyName\": \"Parsec Adapter\", \"HardwareID\": [\"ROOT\\\\Parsec_Virtual\"], \"DisplayIndex\": 1}\r\n"
            . "]\r\n";
        $psDisplays = VirtualDisplayDetector::parsePowerShellJson($psArrayJson, Provenance::Simulated);
        self::assertCount(2, $psDisplays);
        self::assertFalse($psDisplays[0]['is_virtual']);
        self::assertSame(0, $psDisplays[0]['index']);
        self::assertTrue($psDisplays[1]['is_virtual']);
        self::assertSame(1, $psDisplays[1]['index']);
        self::assertSame('simulated', $psDisplays[1]['provenance']);

        // Single JSON object (PowerShell ConvertTo-Json single-item behavior)
        $psSingle = "{\"Name\": \"Sunshine Virtual\", \"Driver\": \"IddSampleDriver\"}\r\n";
        $singleDisplays = VirtualDisplayDetector::parsePowerShellJson($psSingle, Provenance::Simulated);
        self::assertCount(1, $singleDisplays);
        self::assertTrue($singleDisplays[0]['is_virtual']);
        self::assertSame([], VirtualDisplayDetector::parsePowerShellJson('not-json'));

        // Linux xrandr output with CRLF
        $xrandr = "Screen 0: minimum 320 x 200\r\n"
            . "DP-1 connected primary 2560x1440+0+0 (normal left inverted right)\r\n"
            . "HDMI-A-1 disconnected (normal left inverted right)\r\n"
            . "Virtual-1 connected 1920x1080+2560+0 (normal left inverted right)\r\n";
        $xrandrDisplays = VirtualDisplayDetector::parseXrandrOutput($xrandr, Provenance::Simulated);
        self::assertCount(2, $xrandrDisplays);
        self::assertSame('DP-1', $xrandrDisplays[0]['name']);
        self::assertFalse($xrandrDisplays[0]['is_virtual']);
        self::assertSame('Virtual-1', $xrandrDisplays[1]['name']);
        self::assertTrue($xrandrDisplays[1]['is_virtual']);

        // Linux DRM output with CRLF and disconnected connector
        $drm = "card0-DP-1: connected (amdgpu)\r\n"
            . "card0-HDMI-A-1: disconnected (amdgpu)\r\n"
            . "card1-Virtual-1: connected (vkms)\r\n";
        $drmDisplays = VirtualDisplayDetector::parseLinuxDrmOutput($drm, Provenance::Simulated);
        self::assertCount(2, $drmDisplays);
        self::assertFalse($drmDisplays[0]['is_virtual']);
        self::assertTrue($drmDisplays[1]['is_virtual']);
        self::assertSame('card1-Virtual-1', $drmDisplays[1]['name']);
        self::assertSame('vkms', $drmDisplays[1]['adapter']);
    }

    public function testSelectDisplayDeterministicAndRefusesPhysicalFallbackWhenVirtualOnly(): void
    {
        $mixed = [
            ['index' => 2, 'name' => 'IddSampleDriver', 'provenance' => 'simulated'],
            ['index' => 0, 'name' => 'Primary Physical GPU', 'provenance' => 'simulated'],
        ];
        $physicalOnly = [
            ['index' => 0, 'name' => 'Primary Physical GPU', 'provenance' => 'simulated'],
            ['index' => 1, 'name' => 'Secondary HDMI Monitor', 'provenance' => 'simulated'],
        ];

        // Default picks lowest index (0)
        $defaultSel = VirtualDisplayDetector::selectDisplay($mixed);
        self::assertTrue($defaultSel['ok']);
        self::assertSame(0, $defaultSel['display_index']);
        self::assertFalse($defaultSel['is_virtual']);
        self::assertSame('simulated', $defaultSel['provenance']);

        // Virtual-only picks index 2 even though index 0 is physical
        $virtAuto = VirtualDisplayDetector::selectDisplay($mixed, null, true);
        self::assertTrue($virtAuto['ok']);
        self::assertSame(2, $virtAuto['display_index']);
        self::assertTrue($virtAuto['is_virtual']);

        // Virtual-only refuses when no virtual display exists (never falls back to physical monitor)
        $refusedNone = VirtualDisplayDetector::selectDisplay($physicalOnly, null, true);
        self::assertFalse($refusedNone['ok']);
        self::assertNull($refusedNone['display_index']);
        self::assertFalse($refusedNone['is_virtual']);
        self::assertStringContainsString('refusing fallback', $refusedNone['reason']);

        // Virtual-only refuses when requested index is physical
        $refusedPhysical = VirtualDisplayDetector::selectDisplay($mixed, 0, true);
        self::assertFalse($refusedPhysical['ok']);
        self::assertNull($refusedPhysical['display_index']);
        self::assertStringContainsString('physical', $refusedPhysical['reason']);

        // Explicit valid selection (virtual and physical)
        $explicitVirt = VirtualDisplayDetector::selectDisplay($mixed, 2, true);
        self::assertTrue($explicitVirt['ok']);
        self::assertSame(2, $explicitVirt['display_index']);
        self::assertTrue($explicitVirt['is_virtual']);

        $explicitPhys = VirtualDisplayDetector::selectDisplay($physicalOnly, 1, false);
        self::assertTrue($explicitPhys['ok']);
        self::assertSame(1, $explicitPhys['display_index']);
        self::assertFalse($explicitPhys['is_virtual']);

        // Invalid negative, missing, and empty display cases
        $neg = VirtualDisplayDetector::selectDisplay($mixed, -1, false);
        self::assertFalse($neg['ok']);
        $missing = VirtualDisplayDetector::selectDisplay($mixed, 5, false);
        self::assertFalse($missing['ok']);
        $empty = VirtualDisplayDetector::selectDisplay([], null, true);
        self::assertFalse($empty['ok']);
        self::assertSame('untested', $empty['provenance']);
    }

    public function testGuestStreamQuotaEnforcerAllowClampDenyAndPerGuestOverrides(): void
    {
        $enforcer = new GuestStreamQuotaEnforcer(
            defaultMaxFps: 30,
            defaultMaxBitrateKbps: 6_000,
            defaultMaxSessionSeconds: 1800,
            defaultVirtualDisplayOnly: true,
        );

        // Allow when profile fits within quotas and virtual display is verified
        $lowProfile = StreamProfile::presets()['480p30_constrained']; // 30 fps, 2_000 kbps
        $allow = $enforcer->evaluate('guest-a', $lowProfile, [
            'is_virtual_display' => true,
            'requested_duration_seconds' => 600,
        ]);
        self::assertTrue($allow['allowed']);
        self::assertSame('allow', $allow['action']);
        self::assertSame([], $allow['reasons']);
        self::assertSame(30, $allow['profile']->fps);
        self::assertSame(2_000, $allow['profile']->bitrateKbps);

        // Clamp FPS and bitrate when profile exceeds guest ceiling
        $highProfile = StreamProfile::presets()['1080p60_high']; // 60 fps, 25_000 kbps
        $clamp = $enforcer->evaluate('guest-a', $highProfile, [
            'displays' => [['index' => 0, 'name' => 'Virtual Display', 'is_virtual' => true]],
        ]);
        self::assertTrue($clamp['allowed']);
        self::assertSame('clamp', $clamp['action']);
        self::assertSame(30, $clamp['profile']->fps);
        self::assertSame(6_000, $clamp['profile']->bitrateKbps);
        self::assertCount(2, $clamp['reasons']);

        // Deny when virtual display is missing or physical
        $denyPhys = $enforcer->evaluate('guest-a', $lowProfile, ['is_virtual_display' => false]);
        self::assertFalse($denyPhys['allowed']);
        self::assertSame('deny', $denyPhys['action']);
        self::assertNotEmpty($denyPhys['reasons']);

        $denyUnknownDisplay = $enforcer->evaluate('guest-a', $lowProfile, []);
        self::assertFalse($denyUnknownDisplay['allowed']);
        self::assertSame('deny', $denyUnknownDisplay['action']);

        // Deny on elapsed TTL or excessive requested duration
        $denyElapsed = $enforcer->evaluate('guest-a', $lowProfile, [
            'is_virtual_display' => true,
            'session_elapsed_seconds' => 1800,
        ]);
        self::assertFalse($denyElapsed['allowed']);
        self::assertSame('deny', $denyElapsed['action']);

        $denyReqDur = $enforcer->evaluate('guest-a', $lowProfile, [
            'is_virtual_display' => true,
            'requested_duration_seconds' => 1801,
        ]);
        self::assertFalse($denyReqDur['allowed']);
        self::assertSame('deny', $denyReqDur['action']);

        // Deny impossible ceilings (bitrate < 1000 kbps minimum, fps <= 0, sessionSeconds <= 0)
        $denyLowBitrate = $enforcer->evaluate('guest-a', $lowProfile, ['is_virtual_display' => true], [
            'max_bitrate_kbps' => 500,
        ]);
        self::assertFalse($denyLowBitrate['allowed']);
        self::assertSame('deny', $denyLowBitrate['action']);

        $denyZeroFps = $enforcer->evaluate('guest-a', $lowProfile, ['is_virtual_display' => true], [
            'max_fps' => 0,
        ]);
        self::assertFalse($denyZeroFps['allowed']);
        self::assertSame('deny', $denyZeroFps['action']);

        $denyZeroTtl = $enforcer->evaluate('guest-a', $lowProfile, ['is_virtual_display' => true], [
            'max_session_seconds' => 0,
        ]);
        self::assertFalse($denyZeroTtl['allowed']);
        self::assertSame('deny', $denyZeroTtl['action']);

        // Per-guest override using snake_case keys
        $enforcer->setGuestQuota('guest-vip', [
            'max_fps' => 60,
            'max_bitrate_kbps' => 15_000,
            'max_session_seconds' => 3600,
            'virtual_display_only' => false,
        ]);
        $vip = $enforcer->evaluate('guest-vip', $highProfile);
        self::assertTrue($vip['allowed']);
        self::assertSame('clamp', $vip['action']);
        self::assertSame(60, $vip['profile']->fps);
        self::assertSame(15_000, $vip['profile']->bitrateKbps);
        self::assertFalse($enforcer->isSessionExpired('guest-vip', 1000, 4599));
        self::assertTrue($enforcer->isSessionExpired('guest-vip', 1000, 4600));

        $enforcer->removeGuestQuota('guest-vip');
        $afterRemove = $enforcer->evaluate('guest-vip', $lowProfile);
        self::assertFalse($afterRemove['allowed']);
    }

    public function testStreamServerEnforcesGuestQuotasVirtualOnlySpoofProtectionAndTtl(): void
    {
        $guestId = DeviceIdentity::generate();
        $trustStore = new TrustStore();
        $trustStore->trust(
            $guestId->publicKey,
            'guest',
            [CapabilityScope::StreamView],
            PeerTrustTier::TimeBoxedGuest,
            allowedApplications: ['demo-game'],
        );

        $policy = new SharePolicy(
            networkEnabled: true,
            enabledScopes: [CapabilityScope::StreamView],
            wanEnabled: true,
            allowGuestSharing: true,
            maxConcurrentGuests: 1,
            maxWanBitrateKbps: 20_000,
            allowedGuestApplications: ['demo-game'],
        );

        $encoder = new SyntheticCaptureEncoder();
        $enforcer = new GuestStreamQuotaEnforcer(
            defaultMaxFps: 30,
            defaultMaxBitrateKbps: 6_000,
            defaultMaxSessionSeconds: 1,
            defaultVirtualDisplayOnly: true,
        );

        $server = new StreamServer($encoder, $policy, $trustStore, OsEnvironment::LinuxNative);
        $server->setGuestStreamQuotaEnforcer($enforcer);
        $server->setAvailableDisplays([
            ['index' => 0, 'name' => 'Primary Physical Monitor', 'is_virtual' => false],
        ]);

        // Remote guest cannot bypass virtualDisplayOnly by spoofing is_virtual_display in frame header
        $spoofResp = $server->handleFrame(new Frame([
            'op' => 'stream_open',
            'application_id' => 'demo-game',
            'is_virtual_display' => true,
            'profile' => StreamProfile::presets()['1080p60_high']->toArray(),
        ]), $guestId->peerId, NetworkScope::Lan);
        self::assertArrayHasKey('error', $spoofResp->header);
        self::assertStringContainsString('refusing fallback', (string) $spoofResp->header['error']);

        // Provide a virtual display at index 1 alongside physical index 0
        $server->setAvailableDisplays([
            ['index' => 0, 'name' => 'Primary Physical Monitor', 'is_virtual' => false],
            ['index' => 1, 'name' => 'IddSampleDriver', 'is_virtual' => true],
        ]);

        // Requesting physical display index 0 is explicitly denied
        $physResp = $server->handleFrame(new Frame([
            'op' => 'stream_open',
            'application_id' => 'demo-game',
            'requested_display_index' => 0,
            'profile' => StreamProfile::presets()['1080p60_high']->toArray(),
        ]), $guestId->peerId, NetworkScope::Lan);
        self::assertArrayHasKey('error', $physResp->header);
        self::assertStringContainsString('physical', (string) $physResp->header['error']);

        // Excessive requested duration is denied
        $durResp = $server->handleFrame(new Frame([
            'op' => 'stream_open',
            'application_id' => 'demo-game',
            'requested_display_index' => 1,
            'requested_duration_seconds' => 300,
        ]), $guestId->peerId, NetworkScope::Lan);
        self::assertArrayHasKey('error', $durResp->header);
        self::assertStringContainsString('duration', (string) $durResp->header['error']);

        // Valid open clamps both FPS (60 -> 30) and bitrate (25000 -> 6000)
        $openResp = $server->handleFrame(new Frame([
            'op' => 'stream_open',
            'application_id' => 'demo-game',
            'requested_display_index' => 1,
            'profile' => StreamProfile::presets()['1080p60_high']->toArray(),
        ]), $guestId->peerId, NetworkScope::Lan);
        self::assertTrue((bool) ($openResp->header['ok'] ?? false));
        $sessionId = (string) $openResp->header['session']['session_id'];
        self::assertSame(30, $openResp->header['session']['profile']['fps']);
        self::assertSame(6_000, $openResp->header['session']['profile']['bitrate_kbps']);
        self::assertSame(6_000, $openResp->header['session']['max_allowed_bitrate_kbps']);

        // Healthy ABR feedback must never lift FPS or bitrate above guest quota
        $fb1 = $server->applyFeedbackDirect(new ReceiverFeedback($sessionId, 1, 15.0, 1.0, 0.0, 20.0));
        $fb2 = $server->applyFeedbackDirect(new ReceiverFeedback($sessionId, 2, 15.0, 1.0, 0.0, 20.0));
        self::assertLessThanOrEqual(30, $fb1['session']->profile->fps);
        self::assertLessThanOrEqual(30, $fb2['session']->profile->fps);
        self::assertLessThanOrEqual(6_000, $fb2['session']->profile->bitrateKbps);

        // Once guest TTL expires, pulling frames fails and closes the session
        usleep(1_100_000);
        $expiredPull = $server->handleFrame(new Frame([
            'op' => 'stream_pull_frame',
            'session_id' => $sessionId,
            'track' => 'video',
        ]), $guestId->peerId, NetworkScope::Lan);
        self::assertArrayHasKey('error', $expiredPull->header);
        self::assertStringContainsString('TTL expired', (string) $expiredPull->header['error']);

        // Direct open with virtual-only refusal throws RuntimeException
        $server->setAvailableDisplays([['index' => 0, 'name' => 'Physical Only', 'is_virtual' => false]]);
        $this->expectException(RuntimeException::class);
        $server->openSessionDirect($guestId->peerId, 'demo-game', StreamProfile::presets()['720p60_wan']);
    }
}
