<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\AgentProfileResolver;
use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use DateTimeZone;
use DomainException;

final class Configuration
{
    public function __construct(
        private readonly VoiceConfigurationResolver $accounts,
        private readonly AgentProfileResolver $profiles,
    ) {}

    public function resolve(string $tenant, string $profileId, string $kind, ?string $inboundLine = null): array
    {
        $profile = $this->profiles->profile($tenant, $profileId)
            ?? throw new DomainException('Unknown voice profile.');
        $settings = $this->accounts->settings($tenant);
        $lineId = $inboundLine ?? $profile['line'] ?? $settings['line'] ?? config('voice-agent.shared_line');
        $line = is_string($lineId) ? $this->accounts->line($lineId) : null;
        if ($line === null || (isset($line['tenant']) && $line['tenant'] !== $tenant)) {
            throw new DomainException('The line is unavailable in this tenant.');
        }

        if ($kind === 'contact' && (empty($line['third_party']) || ($line['tenant'] ?? null) !== $tenant)) {
            throw new DomainException('Contact calls require an authorized dedicated line.');
        }
        if (!($line[$kind === 'inbound' ? 'inbound' : 'outbound'] ?? false)) {
            throw new DomainException('The line does not permit this call direction.');
        }

        $voiceId = $kind === 'inbound'
            ? ($line['ingress']['account'] ?? null)
            : ($profile['voice_account'] ?? $settings['voice_account'] ?? config('voice-agent.default_voice_account'));
        $carrierId = $line['carrier_account'] ?? $profile['carrier_account']
            ?? $settings['carrier_account'] ?? config('voice-agent.default_carrier_account');
        $llmId = $profile['llm_account'] ?? $settings['llm_account'] ?? config('voice-agent.default_llm_account');
        $voice = $this->allowedAccount('voice', $voiceId, $tenant, $settings);
        $carrier = $this->allowedAccount('carrier', $carrierId, $tenant, $settings);
        $llm = $llmId === null ? [] : $this->allowedAccount('llm', $llmId, $tenant, $settings);

        $driver = $voice['driver'] ?? null;
        if (!in_array($driver, ['openai_live', 'elevenlabs'], true)
            || ($kind === 'inbound' && $driver !== ($line['ingress']['driver'] ?? null))) {
            throw new DomainException('Incompatible voice account.');
        }

        $policy = $this->policy($tenant);
        $duration = min($policy['max_duration_seconds'], (int) ($profile['max_duration_seconds'] ?? $policy['max_duration_seconds']));
        if ($duration < 1 || empty($profile['version']) || empty($profile['instructions'])) {
            throw new DomainException('Incomplete voice profile.');
        }

        $callerId = Data::phone($line['caller_id'] ?? null);
        if ($kind !== 'inbound' && $callerId === null) {
            throw new DomainException('The line requires a valid caller ID.');
        }

        return [
            'profile' => $profileId,
            'version' => (string) $profile['version'],
            'instructions' => $profile['instructions'],
            'first_message' => $profile['first_message'] ?? null,
            'language' => $profile['language'] ?? 'it',
            'voice' => $profile['voice'] ?? $voice['voice'] ?? null,
            'model' => $profile['model'] ?? $voice['model'] ?? null,
            'delegation_model' => $profile['delegation_model'] ?? $voice['delegation_model'] ?? null,
            'llm_model' => $profile['llm_model'] ?? null,
            'llm_tasks' => $profile['llm_tasks'] ?? [],
            'tools' => array_values($profile['tools'] ?? []),
            'duration' => $duration,
            'agent_id' => $profile['agent_ids'][$voiceId] ?? $profile['agent_id'] ?? null,
            'phone_id' => $line['phone_ids'][$voiceId] ?? null,
            'shared' => $lineId === config('voice-agent.shared_line'),
            'owner' => $line['owners'][$tenant] ?? $settings['owner'] ?? $line['owner'] ?? null,
            'caller_id' => $callerId,
            'driver' => $driver,
            'project_id' => $voice['project_id'] ?? null,
            'voice_account' => $voiceId,
            'carrier_account' => $carrierId,
            'carrier_trunk' => $line[$kind === 'inbound' ? 'inbound_cdr_trunk' : 'outbound_cdr_trunk'] ?? null,
            'llm_account' => $llmId,
            'line' => $lineId,
            'policy' => $policy,
            'tariff' => array_intersect_key($settings['tariff'] ?? [], array_flip([
                'version', 'currency', 'rates', 'included_seconds', 'fixed_fees',
            ])),
            'byok' => array_keys(array_filter([
                'voice' => ($voice['tenant'] ?? null) === $tenant,
                'carrier' => ($carrier['tenant'] ?? null) === $tenant,
                'llm' => ($llm['tenant'] ?? null) === $tenant,
            ])),
        ];
    }

    public function policy(string $tenant): array
    {
        $policy = array_replace(config('voice-agent.policy'), $this->accounts->settings($tenant)['policy'] ?? []);
        new DateTimeZone($policy['timezone']);
        foreach (['start', 'end', 'digest_at'] as $field) {
            if ($policy[$field] !== null && !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $policy[$field])) {
                throw new DomainException('Invalid voice schedule.');
            }
        }

        return $policy;
    }

    private function allowedAccount(string $component, ?string $id, string $tenant, array $settings): array
    {
        $account = $id === null ? null : $this->accounts->account($component, $id);
        $allowed = $settings['allowed_accounts'][$component] ?? null;
        if ($account === null || (isset($account['tenant']) && $account['tenant'] !== $tenant)
            || ($allowed !== null && !in_array($id, $allowed, true))) {
            throw new DomainException("The $component account is unavailable in this tenant.");
        }

        return $account;
    }
}
