<?php

namespace Bramato\VoiceAgent\Drivers;

final readonly class DialResult
{
    public function __construct(
        public string $state,
        public ?string $remoteId = null,
        public ?string $sipId = null,
        public ?string $reason = null,
    ) {}

    public function evidence(): array
    {
        return ['remote_id' => $this->remoteId, 'sip_id' => $this->sipId, 'reason' => $this->reason];
    }
}
