<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream;

use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use Valgorithms\Rigmesh\Protocol\Dto\IceCandidate;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;
use Valgorithms\Rigmesh\Security\DeviceIdentity;
use Valgorithms\Rigmesh\Security\SharePolicy;
use Valgorithms\Rigmesh\Security\TrustStore;
use Valgorithms\Rigmesh\Stream\Capture\CaptureEncoderInterface;
use Valgorithms\Rigmesh\Stream\Model\MediaTrack;
use Valgorithms\Rigmesh\Stream\Model\ReceiverFeedback;
use Valgorithms\Rigmesh\Stream\Model\StreamProfile;
use Valgorithms\Rigmesh\Stream\Model\StreamSessionDescriptor;
use Valgorithms\Rigmesh\Stream\Packet\MediaPacketCodec;
use Valgorithms\Rigmesh\Transport\TcpTransportServer;
use Valgorithms\Rigmesh\Transport\Wan\RelayPeerEndpoint;
use Valgorithms\Rigmesh\Transport\Wan\UdpTransportServer;

/**
 * Policy-guarded LAN/WAN adaptive media streaming server.
 *
 * Default-closed:
 * - listenTcp() requires SharePolicy::networkEnabled
 * - listenUdp() and connectRelay() require SharePolicy::networkEnabled && SharePolicy::wanEnabled
 *
 * Enforces CapabilityScope::StreamView, application allowlists, SharePolicy::maxWanBitrateKbps
 * hard ceilings, live TrustStore revocation checks, and emergency stop on every frame/RPC.
 */
final class StreamServer
{
    public readonly AdaptiveBitrateController $abr;

    private ?TcpTransportServer $tcpServer = null;
    private ?UdpTransportServer $udpServer = null;
    private ?RelayPeerEndpoint $relayEndpoint = null;

    /** @var array<string, array{desc: StreamSessionDescriptor, next_video_id: int, next_audio_id: int}> */
    private array $sessions = [];

    public function __construct(
        private readonly CaptureEncoderInterface $encoder,
        private readonly SharePolicy $policy,
        private readonly TrustStore $trustStore,
        private readonly OsEnvironment $osEnv = OsEnvironment::Unknown,
        ?AdaptiveBitrateController $abr = null,
    ) {
        $this->abr = $abr ?? new AdaptiveBitrateController();
    }

    public function listenTcp(DeviceIdentity $identity, string $uri = '127.0.0.1:0', ?LoopInterface $loop = null): string
    {
        if (!$this->policy->networkEnabled) {
            throw new RuntimeException('Cannot start stream TCP listener: SharePolicy disables network sharing.');
        }

        $server = new TcpTransportServer(
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::Lan),
            loop: $loop,
        );
        $addr = $server->listen($uri);
        $this->tcpServer = $server;

        return $addr;
    }

    public function listenUdp(
        DeviceIdentity $identity,
        string $uri = '127.0.0.1:0',
        ?LoopInterface $loop = null,
        bool $enableStunResponder = false,
    ): string {
        if (!$this->policy->networkEnabled || !$this->policy->wanEnabled) {
            throw new RuntimeException('Cannot start stream UDP listener: SharePolicy disables WAN/network sharing.');
        }

        $server = new UdpTransportServer(
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::WanDirect),
            loop: $loop,
            codec: null,
            datagramHandler: null,
            enableStunResponder: $enableStunResponder,
        );
        $addr = $server->listen($uri);
        $this->udpServer = $server;

        return $addr;
    }

    /**
     * @param list<IceCandidate> $candidates
     * @return PromiseInterface<void>
     */
    public function connectRelay(
        string $relayUri,
        DeviceIdentity $identity,
        array $candidates = [],
        ?LoopInterface $loop = null,
    ): PromiseInterface {
        if (!$this->policy->networkEnabled || !$this->policy->wanEnabled) {
            throw new RuntimeException('Cannot connect stream server to blind relay: SharePolicy disables WAN/network sharing.');
        }

        $endpoint = new RelayPeerEndpoint(
            relayUri: $relayUri,
            identity: $identity,
            trustStore: $this->trustStore,
            handler: fn (Frame $frame, string $peerId): Frame => $this->handleFrame($frame, $peerId, NetworkScope::WanRelayed),
            timeoutSeconds: 5.0,
            loop: $loop,
        );
        $this->relayEndpoint = $endpoint;

        return $endpoint->connect($candidates);
    }

    public function isListening(): bool
    {
        return ($this->tcpServer !== null && $this->tcpServer->address() !== null)
            || ($this->udpServer !== null && $this->udpServer->address() !== null)
            || $this->relayEndpoint !== null;
    }

    public function handleFrame(Frame $frame, string $remotePeerId, NetworkScope $networkScope = NetworkScope::Lan): Frame
    {
        if ($this->policy->isEmergencyStopped()) {
            $this->closeAllSessions();

            return new Frame(['error' => 'Emergency stop is active on this machine.']);
        }
        if (!$this->trustStore->isTrusted($remotePeerId)) {
            $this->closeSessionsForPeer($remotePeerId);

            return new Frame(['error' => 'untrusted, expired, or revoked peer']);
        }

        $op = (string) ($frame->header['op'] ?? '');
        try {
            return match ($op) {
                'stream_open' => $this->handleOpen($frame, $remotePeerId, $networkScope),
                'stream_pull_frame' => $this->handlePullFrame($frame, $remotePeerId, $networkScope),
                'stream_feedback' => $this->handleFeedback($frame, $remotePeerId, $networkScope),
                'stream_request_idr' => $this->handleRequestIdr($frame, $remotePeerId, $networkScope),
                'stream_close' => $this->handleClose($frame, $remotePeerId),
                'stream_status' => new Frame(['ok' => true, ...$this->status()]),
                default => new Frame(['error' => "unsupported stream op: {$op}"]),
            };
        } catch (Throwable $e) {
            return new Frame(['error' => PrivacySanitizer::sanitizeString($e->getMessage())]);
        }
    }

    public function openSessionDirect(
        string $peerId,
        string $applicationId,
        ?StreamProfile $requestedProfile = null,
        NetworkScope $networkScope = NetworkScope::Loopback,
    ): StreamSessionDescriptor {
        $cap = max(AdaptiveBitrateController::MIN_BITRATE_KBPS, $this->policy->maxWanBitrateKbps);
        $base = $requestedProfile ?? StreamProfile::presets()['720p60_wan'];
        $clamped = $base->withBitrateKbps(min($base->bitrateKbps, $cap));
        $this->encoder->configure($clamped);
        $this->encoder->requestKeyframe();

        $sessionId = 'strm_' . bin2hex(random_bytes(8));
        $desc = new StreamSessionDescriptor(
            sessionId: $sessionId,
            peerId: $peerId,
            applicationId: $applicationId,
            networkScope: $networkScope,
            profile: $clamped,
            maxAllowedBitrateKbps: $cap,
            active: true,
            idrPending: true,
            startedAtUnix: time(),
            provenance: $this->encoder->provenance(),
            osEnv: $this->osEnv,
        );
        $this->sessions[$sessionId] = ['desc' => $desc, 'next_video_id' => 1, 'next_audio_id' => 1];

        return $desc;
    }

    /**
     * @return array{session: StreamSessionDescriptor, action: string, idr_requested: bool}
     */
    public function applyFeedbackDirect(ReceiverFeedback $feedback): array
    {
        $state = $this->sessions[$feedback->sessionId] ?? null;
        if ($state === null || !$state['desc']->active) {
            throw new RuntimeException("Unknown or closed stream session '{$feedback->sessionId}'.");
        }
        $old = $state['desc'];
        $hardCap = min($old->maxAllowedBitrateKbps, max(AdaptiveBitrateController::MIN_BITRATE_KBPS, $this->policy->maxWanBitrateKbps));
        $eval = $this->abr->evaluate($old->profile, $feedback, $hardCap);
        $this->encoder->configure($eval['profile']);
        if ($eval['request_idr']) {
            $this->encoder->requestKeyframe();
        }
        $updated = new StreamSessionDescriptor(
            sessionId: $old->sessionId,
            peerId: $old->peerId,
            applicationId: $old->applicationId,
            networkScope: $old->networkScope,
            profile: $eval['profile'],
            maxAllowedBitrateKbps: $hardCap,
            active: $old->active,
            idrPending: $old->idrPending || $eval['request_idr'],
            framesSent: $old->framesSent,
            audioPacketsSent: $old->audioPacketsSent,
            idrRequests: $old->idrRequests + ($eval['request_idr'] ? 1 : 0),
            droppedFrames: $old->droppedFrames,
            startedAtUnix: $old->startedAtUnix,
            provenance: $old->provenance,
            osEnv: $old->osEnv,
        );
        $this->sessions[$feedback->sessionId]['desc'] = $updated;

        return ['session' => $updated, 'action' => $eval['action'], 'idr_requested' => $eval['request_idr']];
    }

    public function requestIdrDirect(string $sessionId): StreamSessionDescriptor
    {
        $state = $this->sessions[$sessionId] ?? null;
        if ($state === null || !$state['desc']->active) {
            throw new RuntimeException("Unknown or closed stream session '{$sessionId}'.");
        }
        $old = $state['desc'];
        $this->encoder->requestKeyframe();
        $updated = new StreamSessionDescriptor(
            sessionId: $old->sessionId,
            peerId: $old->peerId,
            applicationId: $old->applicationId,
            networkScope: $old->networkScope,
            profile: $old->profile,
            maxAllowedBitrateKbps: $old->maxAllowedBitrateKbps,
            active: true,
            idrPending: true,
            framesSent: $old->framesSent,
            audioPacketsSent: $old->audioPacketsSent,
            idrRequests: $old->idrRequests + 1,
            droppedFrames: $old->droppedFrames,
            startedAtUnix: $old->startedAtUnix,
            provenance: $old->provenance,
            osEnv: $old->osEnv,
        );
        $this->sessions[$sessionId]['desc'] = $updated;

        return $updated;
    }

    public function closeSessionDirect(string $sessionId): bool
    {
        $state = $this->sessions[$sessionId] ?? null;
        if ($state === null) {
            return false;
        }
        $old = $state['desc'];
        $this->sessions[$sessionId]['desc'] = new StreamSessionDescriptor(
            sessionId: $old->sessionId,
            peerId: $old->peerId,
            applicationId: $old->applicationId,
            networkScope: $old->networkScope,
            profile: $old->profile,
            maxAllowedBitrateKbps: $old->maxAllowedBitrateKbps,
            active: false,
            idrPending: false,
            framesSent: $old->framesSent,
            audioPacketsSent: $old->audioPacketsSent,
            idrRequests: $old->idrRequests,
            droppedFrames: $old->droppedFrames,
            startedAtUnix: $old->startedAtUnix,
            provenance: $old->provenance,
            osEnv: $old->osEnv,
        );

        return true;
    }

    /**
     * Fragment the next encoded video frame into MTU-safe RMMS datagrams and push over encrypted UDP.
     * Returns the number of datagram fragments transmitted (0 if blocked by revocation/emergency stop).
     */
    public function pushNextVideoFrameToUdp(string $sessionId, ?string $sessionToken = null): int
    {
        return $this->pushNextTrackToUdp($sessionId, MediaTrack::Video, $sessionToken);
    }

    public function pushNextAudioFrameToUdp(string $sessionId, ?string $sessionToken = null): int
    {
        return $this->pushNextTrackToUdp($sessionId, MediaTrack::Audio, $sessionToken);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $active = [];
        foreach ($this->sessions as $state) {
            if ($state['desc']->active) {
                $active[] = $state['desc']->toArray();
            }
        }

        return [
            'encoder' => $this->encoder->backendName(),
            'supported_codecs' => $this->encoder->supportedCodecs(),
            'provenance' => $this->encoder->provenance()->value,
            'listening' => $this->isListening(),
            'max_wan_bitrate_kbps' => $this->policy->maxWanBitrateKbps,
            'active_sessions' => count($active),
            'sessions' => $active,
            'emergency_stopped' => $this->policy->isEmergencyStopped(),
        ];
    }

    public function close(): void
    {
        $this->closeAllSessions();
        if ($this->tcpServer !== null) {
            $this->tcpServer->close();
            $this->tcpServer = null;
        }
        if ($this->udpServer !== null) {
            $this->udpServer->close();
            $this->udpServer = null;
        }
        if ($this->relayEndpoint !== null) {
            $this->relayEndpoint->close();
            $this->relayEndpoint = null;
        }
        $this->encoder->close();
    }

    private function pushNextTrackToUdp(string $sessionId, MediaTrack $track, ?string $sessionToken): int
    {
        if ($this->udpServer === null || $this->policy->isEmergencyStopped()) {
            return 0;
        }
        $state = $this->sessions[$sessionId] ?? null;
        if ($state === null || !$state['desc']->active) {
            return 0;
        }
        $desc = $state['desc'];
        if (!$this->trustStore->isTrusted($desc->peerId)) {
            $this->closeSessionDirect($sessionId);

            return 0;
        }

        $tokens = $sessionToken !== null ? [$sessionToken] : $this->udpServer->activeSessionTokens();
        if ($tokens === []) {
            return 0;
        }

        $frame = $this->captureAndAdvance($sessionId, $track);
        $maxPayload = max(16, $desc->profile->maxPacketBytes - MediaPacketCodec::HEADER_BYTES);
        $packets = MediaPacketCodec::fragment($frame, $maxPayload);
        $sent = 0;
        foreach ($tokens as $tok) {
            foreach ($packets as $pkt) {
                if ($this->udpServer->sendDatagram($tok, $pkt)) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    private function captureAndAdvance(string $sessionId, MediaTrack $track): Model\EncodedFrame
    {
        $state = $this->sessions[$sessionId];
        $old = $state['desc'];
        $ptsUs = (int) (hrtime(true) / 1_000);

        if ($track === MediaTrack::Video) {
            $fid = $state['next_video_id'];
            $frame = $this->encoder->captureVideoFrame($fid, $ptsUs);
            $this->sessions[$sessionId]['next_video_id'] = $fid + 1;
            $this->sessions[$sessionId]['desc'] = new StreamSessionDescriptor(
                sessionId: $old->sessionId,
                peerId: $old->peerId,
                applicationId: $old->applicationId,
                networkScope: $old->networkScope,
                profile: $old->profile,
                maxAllowedBitrateKbps: $old->maxAllowedBitrateKbps,
                active: $old->active,
                idrPending: $frame->isKeyframe ? false : $old->idrPending,
                framesSent: $old->framesSent + 1,
                audioPacketsSent: $old->audioPacketsSent,
                idrRequests: $old->idrRequests,
                droppedFrames: $old->droppedFrames,
                startedAtUnix: $old->startedAtUnix,
                provenance: $old->provenance,
                osEnv: $old->osEnv,
            );

            return $frame;
        }

        $aid = $state['next_audio_id'];
        $frame = $this->encoder->captureAudioFrame($aid, $ptsUs);
        $this->sessions[$sessionId]['next_audio_id'] = $aid + 1;
        $this->sessions[$sessionId]['desc'] = new StreamSessionDescriptor(
            sessionId: $old->sessionId,
            peerId: $old->peerId,
            applicationId: $old->applicationId,
            networkScope: $old->networkScope,
            profile: $old->profile,
            maxAllowedBitrateKbps: $old->maxAllowedBitrateKbps,
            active: $old->active,
            idrPending: $old->idrPending,
            framesSent: $old->framesSent,
            audioPacketsSent: $old->audioPacketsSent + 1,
            idrRequests: $old->idrRequests,
            droppedFrames: $old->droppedFrames,
            startedAtUnix: $old->startedAtUnix,
            provenance: $old->provenance,
            osEnv: $old->osEnv,
        );

        return $frame;
    }

    private function handleOpen(Frame $frame, string $remotePeerId, NetworkScope $networkScope): Frame
    {
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null) {
            return new Frame(['error' => 'untrusted peer']);
        }
        $appId = (string) ($frame->header['application_id'] ?? '');
        $decision = $this->policy->authorize($peer, CapabilityScope::StreamView, [
            'network_scope' => $networkScope,
            'application_id' => $appId,
        ]);
        if (!$decision->allowed) {
            return new Frame(['error' => PrivacySanitizer::sanitizeString($decision->reason)]);
        }

        $requested = isset($frame->header['profile']) && is_array($frame->header['profile'])
            ? StreamProfile::fromArray($frame->header['profile'])
            : null;
        $desc = $this->openSessionDirect($remotePeerId, $appId, $requested, $networkScope);

        return new Frame(['ok' => true, 'session' => $desc->toArray()]);
    }

    private function handlePullFrame(Frame $frame, string $remotePeerId, NetworkScope $networkScope): Frame
    {
        $sessionId = (string) ($frame->header['session_id'] ?? '');
        $state = $this->sessions[$sessionId] ?? null;
        if ($state === null || !$state['desc']->active || $state['desc']->peerId !== $remotePeerId) {
            return new Frame(['error' => 'stream session not found or unauthorized']);
        }
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null) {
            return new Frame(['error' => 'untrusted peer']);
        }
        $decision = $this->policy->authorize($peer, CapabilityScope::StreamView, [
            'network_scope' => $networkScope,
            'application_id' => $state['desc']->applicationId,
        ]);
        if (!$decision->allowed) {
            $this->closeSessionDirect($sessionId);

            return new Frame(['error' => PrivacySanitizer::sanitizeString($decision->reason)]);
        }

        $track = MediaTrack::tryFrom((string) ($frame->header['track'] ?? 'video')) ?? MediaTrack::Video;
        $encoded = $this->captureAndAdvance($sessionId, $track);

        return new Frame(['ok' => true, 'frame' => $encoded->toSafeSummaryArray()], $encoded->payload);
    }

    private function handleFeedback(Frame $frame, string $remotePeerId, NetworkScope $networkScope): Frame
    {
        $raw = $frame->header['feedback'] ?? null;
        if (!is_array($raw)) {
            return new Frame(['error' => 'missing feedback object']);
        }
        $fb = ReceiverFeedback::fromArray($raw);
        $state = $this->sessions[$fb->sessionId] ?? null;
        if ($state === null || !$state['desc']->active || $state['desc']->peerId !== $remotePeerId) {
            return new Frame(['error' => 'stream session not found or unauthorized']);
        }
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null) {
            return new Frame(['error' => 'untrusted peer']);
        }
        $decision = $this->policy->authorize($peer, CapabilityScope::StreamView, [
            'network_scope' => $networkScope,
            'application_id' => $state['desc']->applicationId,
        ]);
        if (!$decision->allowed) {
            $this->closeSessionDirect($fb->sessionId);

            return new Frame(['error' => PrivacySanitizer::sanitizeString($decision->reason)]);
        }

        $res = $this->applyFeedbackDirect($fb);

        return new Frame([
            'ok' => true,
            'action' => $res['action'],
            'idr_requested' => $res['idr_requested'],
            'session' => $res['session']->toArray(),
        ]);
    }

    private function handleRequestIdr(Frame $frame, string $remotePeerId, NetworkScope $networkScope): Frame
    {
        $sessionId = (string) ($frame->header['session_id'] ?? '');
        $state = $this->sessions[$sessionId] ?? null;
        if ($state === null || !$state['desc']->active || $state['desc']->peerId !== $remotePeerId) {
            return new Frame(['error' => 'stream session not found or unauthorized']);
        }
        $peer = $this->trustStore->get($remotePeerId);
        if ($peer === null) {
            return new Frame(['error' => 'untrusted peer']);
        }
        $decision = $this->policy->authorize($peer, CapabilityScope::StreamView, [
            'network_scope' => $networkScope,
            'application_id' => $state['desc']->applicationId,
        ]);
        if (!$decision->allowed) {
            return new Frame(['error' => PrivacySanitizer::sanitizeString($decision->reason)]);
        }

        $updated = $this->requestIdrDirect($sessionId);

        return new Frame(['ok' => true, 'session' => $updated->toArray()]);
    }

    private function handleClose(Frame $frame, string $remotePeerId): Frame
    {
        $sessionId = (string) ($frame->header['session_id'] ?? '');
        $state = $this->sessions[$sessionId] ?? null;
        if ($state !== null && $state['desc']->peerId !== $remotePeerId) {
            return new Frame(['error' => 'cannot close another peer stream session']);
        }

        return new Frame(['ok' => true, 'closed' => $this->closeSessionDirect($sessionId)]);
    }

    private function closeSessionsForPeer(string $peerId): void
    {
        foreach ($this->sessions as $sessionId => $state) {
            if ($state['desc']->peerId === $peerId && $state['desc']->active) {
                $this->closeSessionDirect($sessionId);
            }
        }
    }

    private function closeAllSessions(): void
    {
        foreach (array_keys($this->sessions) as $sessionId) {
            $this->closeSessionDirect($sessionId);
        }
    }
}
