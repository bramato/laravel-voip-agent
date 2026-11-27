<?php

namespace Bramato\VoiceAgent\Contracts;

interface TenantResolver
{
    public function tenant(): string;

    public function actor(): ?string;

    public function mayDial(string $tenant, string $actor, string $kind, string $recipientId, string $profileId): bool;
}
