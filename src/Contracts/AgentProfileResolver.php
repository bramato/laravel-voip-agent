<?php

namespace Bramato\VoiceAgent\Contracts;

interface AgentProfileResolver
{
    public function profile(string $tenant, string $id): ?array;
}
