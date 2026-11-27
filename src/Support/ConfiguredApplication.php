<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\AgentProfileResolver;
use Bramato\VoiceAgent\Contracts\TenantResolver;
use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

final class ConfiguredApplication implements AgentProfileResolver, TenantResolver, VoiceConfigurationResolver
{
    public function tenant(): string
    {
        return config('voice-agent.single_tenant');
    }

    public function actor(): ?string
    {
        $id = Auth::id();

        return $id === null ? null : (string) $id;
    }

    public function mayDial(string $tenant, string $actor, string $kind, string $recipientId, string $profileId): bool
    {
        return $tenant === $this->tenant() && $actor === $this->actor()
            && (($kind !== 'contact' && $actor === $recipientId)
                || Gate::allows('voice-agent.dial', [$tenant, $kind, $recipientId, $profileId]));
    }

    public function settings(string $tenant): array
    {
        return config('voice-agent.tenants', [])[$tenant] ?? [];
    }

    public function account(string $component, string $id): ?array
    {
        return config("voice-agent.{$component}_accounts", [])[$id] ?? null;
    }

    public function line(string $id): ?array
    {
        return config('voice-agent.lines', [])[$id] ?? null;
    }

    public function inboundLine(string $driver, string $account, ?string $identity): ?string
    {
        $matches = [];

        foreach (config('voice-agent.lines', []) as $id => $line) {
            $ingress = $line['ingress'] ?? [];
            if (($ingress['driver'] ?? null) === $driver && ($ingress['account'] ?? null) === $account
                && (!isset($ingress['identity']) || $ingress['identity'] === $identity)) {
                $matches[] = $id;
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function extension(string $line, string $code): ?string
    {
        $tenant = $this->line($line)['extensions'][$code] ?? null;

        return is_string($tenant) && $tenant !== '' ? $tenant : null;
    }

    public function recipient(string $tenant, string $kind, string $id): ?string
    {
        $recipient = config('voice-agent.recipients', [])[$tenant][$id] ?? [];
        if (!($recipient['verified'] ?? false) || !in_array($kind, $recipient['purposes'] ?? [], true)) {
            return null;
        }

        return Data::phone($recipient['number'] ?? null);
    }

    public function tenants(): iterable
    {
        return array_unique([$this->tenant(), ...array_keys(config('voice-agent.tenants', []))]);
    }

    public function profile(string $tenant, string $id): ?array
    {
        $base = config('voice-agent.profiles', [])[$id] ?? null;
        $override = $this->settings($tenant)['profiles'][$id] ?? null;

        return $override === null ? $base : array_replace($base ?? [], $override);
    }

    public function officeInfo(string $tenant, string $topic): ?string
    {
        return config('voice-agent.office_info', [])[$tenant][$topic] ?? null;
    }
}
