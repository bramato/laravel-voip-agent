<?php

namespace Bramato\VoiceAgent\Events;

final readonly class ChargeConfirmed
{
    public function __construct(
        public string $eventId,
        public string $tenant,
        public string $usageId,
        public string $kind,
        public string $currency,
        public string $amount,
    ) {}
}
