<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Stream\Model;

use Valgorithms\Rigmesh\Protocol\Enum\NetworkScope;
use Valgorithms\Rigmesh\Protocol\Enum\OsEnvironment;
use Valgorithms\Rigmesh\Protocol\Enum\Provenance;

final readonly class StreamSessionDescriptor
{
    public function __construct(
        public string $sessionId,
        public string $peerId,
        public string $applicationId,
        public NetworkScope $networkScope,
        public StreamProfile $profile,
        public int $maxAllowedBitrateKbps,
        public bool $active = true,
        public bool $idrPending = false,
        public int $framesSent = 0,
        public int $audioPacketsSent = 0,
        public int $idrRequests = 0,
        public int $droppedFrames = 0,
        public int $startedAtUnix = 0,
        public Provenance $provenance = Provenance::Simulated,
        public OsEnvironment $osEnv = OsEnvironment::Unknown,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'session_id' => $this->sessionId,
            'peer_id' => $this->peerId,
            'application_id' => $this->applicationId,
            'network_scope' => $this->networkScope->value,
            'profile' => $this->profile->toArray(),
            'max_allowed_bitrate_kbps' => $this->maxAllowedBitrateKbps,
            'active' => $this->active,
            'idr_pending' => $this->idrPending,
            'frames_sent' => $this->framesSent,
            'audio_packets_sent' => $this->audioPacketsSent,
            'idr_requests' => $this->idrRequests,
            'dropped_frames' => $this->droppedFrames,
            'started_at_unix' => $this->startedAtUnix,
            'provenance' => $this->provenance->value,
            'os_env' => $this->osEnv->value,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<string, mixed> $prof */
        $prof = is_array($data['profile'] ?? null) ? $data['profile'] : [];

        return new self(
            sessionId: (string) ($data['session_id'] ?? ''),
            peerId: (string) ($data['peer_id'] ?? ''),
            applicationId: (string) ($data['application_id'] ?? ''),
            networkScope: NetworkScope::tryFrom((string) ($data['network_scope'] ?? 'lan')) ?? NetworkScope::Lan,
            profile: StreamProfile::fromArray($prof),
            maxAllowedBitrateKbps: (int) ($data['max_allowed_bitrate_kbps'] ?? 25_000),
            active: (bool) ($data['active'] ?? false),
            idrPending: (bool) ($data['idr_pending'] ?? false),
            framesSent: (int) ($data['frames_sent'] ?? 0),
            audioPacketsSent: (int) ($data['audio_packets_sent'] ?? 0),
            idrRequests: (int) ($data['idr_requests'] ?? 0),
            droppedFrames: (int) ($data['dropped_frames'] ?? 0),
            startedAtUnix: (int) ($data['started_at_unix'] ?? 0),
            provenance: Provenance::tryFrom((string) ($data['provenance'] ?? 'untested')) ?? Provenance::Untested,
            osEnv: OsEnvironment::tryFrom((string) ($data['os_env'] ?? 'unknown')) ?? OsEnvironment::Unknown,
        );
    }
}
