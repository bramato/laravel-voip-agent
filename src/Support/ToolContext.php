<?php

namespace Bramato\VoiceAgent\Support;

final readonly class ToolContext
{
    public function __construct(
        public string $callId,
        public string $tenant,
        public string $direction,
        public string $profile,
        public ?string $recipientId,
        public bool $confirmed,
        public string $invocation,
    ) {}
}
