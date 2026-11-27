<?php

namespace Bramato\VoiceAgent\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

final readonly class BriefingAcknowledged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $callId,
        public string $tenant,
        public ?string $relatedId = null,
    ) {}
}
