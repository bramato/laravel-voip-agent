<?php

namespace Bramato\VoiceAgent\Setup;

use Bramato\VoiceAgent\Contracts\AgentProfileResolver;

final readonly class RuntimeProfiles implements AgentProfileResolver
{
    public function __construct(private AgentProfileResolver $base, private SetupStore $setups) {}

    public function profile(string $tenant, string $id): ?array
    {
        $setup = $this->setups->forTenant($tenant);
        if ($setup === null || !in_array($id, ['receptionist', 'owner_briefing'], true)) {
            return $this->base->profile($tenant, $id);
        }

        return $setup->profile($id);
    }
}
