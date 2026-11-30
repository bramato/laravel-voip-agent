<?php

namespace Bramato\VoiceAgent\Setup;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;

final readonly class RuntimeConfiguration implements VoiceConfigurationResolver
{
    public function __construct(private VoiceConfigurationResolver $base, private SetupStore $setups) {}

    public function settings(string $tenant): array
    {
        $settings = $this->base->settings($tenant);
        $setup = $this->setups->forTenant($tenant);
        if ($setup === null) {
            return $settings;
        }

        $settings = array_replace_recursive($settings, $setup->settings());
        foreach (['voice', 'carrier'] as $component) {
            if (isset($settings['allowed_accounts'][$component])) {
                $settings['allowed_accounts'][$component][] = $setup->alias($component);
            }
        }

        return $settings;
    }

    public function account(string $component, string $id): ?array
    {
        $setup = in_array($component, ['voice', 'carrier'], true) ? $this->setups->byAlias($id, $component) : null;

        return match (true) {
            $setup === null => $this->base->account($component, $id),
            $component === 'voice' => $setup->voiceAccount(),
            default => $setup->carrierAccount(),
        };
    }

    public function line(string $id): ?array
    {
        return $this->setups->byAlias($id, 'line')?->line() ?? $this->base->line($id);
    }

    public function inboundLine(string $driver, string $account, ?string $identity): ?string
    {
        $setup = $this->setups->byAlias($account, 'voice');
        if ($setup === null) {
            return $this->base->inboundLine($driver, $account, $identity);
        }
        if (!$setup->inbound() || $setup->provider() !== $driver
            || ($driver === 'elevenlabs' && ($identity === null || $identity !== $setup->profile('receptionist')['agent_id']))) {
            return null;
        }

        return $setup->alias('line');
    }

    public function extension(string $line, string $code): ?string
    {
        return $this->base->extension($line, $code);
    }

    public function recipient(string $tenant, string $kind, string $id): ?string
    {
        return $this->base->recipient($tenant, $kind, $id);
    }

    public function tenants(): iterable
    {
        $seen = [];
        foreach ($this->base->tenants() as $tenant) {
            $seen[$tenant] = true;
            yield $tenant;
        }
        foreach ($this->setups->installations() as $setup) {
            if (!isset($seen[$setup->tenant])) {
                yield $setup->tenant;
            }
        }
    }

    public function officeInfo(string $tenant, string $topic): ?string
    {
        return $this->base->officeInfo($tenant, $topic);
    }
}
