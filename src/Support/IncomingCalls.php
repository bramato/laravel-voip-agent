<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class IncomingCalls
{
    public function __construct(
        private readonly VoiceConfigurationResolver $settings,
        private readonly Configuration $configuration,
    ) {}

    public function inbound(string $driver, string $account, array $evidence): ?object
    {
        if (empty($evidence['remote_id'])) {
            return null;
        }
        $existing = $this->bySession($driver, $account, $evidence['remote_id']);
        if ($existing) {
            return $existing->direction === 'inbound' ? $existing : null;
        }

        $lineId = $this->settings->inboundLine($driver, $account, $evidence['identity'] ?? $evidence['agent'] ?? null);
        $line = $lineId === null ? null : $this->settings->line($lineId);
        if ($line === null || (isset($evidence['called']) && ($line['did'] ?? $line['caller_id'] ?? null) !== $evidence['called'])) {
            return null;
        }

        $tenant = $lineId === config('voice-agent.shared_line') && !isset($line['tenant'])
            ? config('voice-agent.platform_tenant')
            : ($line['tenant'] ?? config('voice-agent.single_tenant'));

        try {
            $config = $this->configuration->resolve($tenant, $line['profile'] ?? 'receptionist', 'inbound', $lineId);
        } catch (DomainException) {
            return null;
        }
        if ($config['voice_account'] !== $account || $config['driver'] !== $driver
            || ($driver === 'elevenlabs' && $config['agent_id'] !== ($evidence['agent'] ?? null))) {
            return null;
        }

        $now = Data::now();
        DB::table('voice_calls')->insertOrIgnore([
            'id' => Data::id(),
            'tenant' => $tenant,
            'driver' => $driver,
            'account' => $account,
            'line' => $lineId,
            'remote_id' => $evidence['remote_id'],
            'sip_id' => $evidence['sip_id'] ?? null,
            'caller' => isset($evidence['caller']) ? Crypt::encryptString($evidence['caller']) : null,
            'direction' => 'inbound',
            'status' => 'pending',
            'configuration' => Data::json($config),
            'routing_closed' => $tenant !== config('voice-agent.platform_tenant'),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->bySession($driver, $account, $evidence['remote_id']);
    }

    public function elevenLabs(string $account, array $evidence, bool $trustedIngress = false): ?object
    {
        $query = DB::table('voice_calls')->where(['driver' => 'elevenlabs', 'account' => $account]);
        $call = isset($evidence['remote_id']) ? (clone $query)->where('remote_id', $evidence['remote_id'])->first() : null;
        if (isset($evidence['token'])) {
            $callId = DB::table('voice_dial_attempts')->where('token', $evidence['token'])->value('call_id');
            if ($callId === null || ($call !== null && $call->id !== $callId)) {
                return null;
            }
            $call ??= (clone $query)->where('id', $callId)->first();
            if (!$call) {
                return null;
            }
        }
        if ($call === null && isset($evidence['sip_id'])) {
            $matches = (clone $query)->where('sip_id', $evidence['sip_id'])->limit(2)->get();
            $call = $matches->count() === 1 ? $matches->first() : null;
        }
        if ($call === null && !isset($evidence['token']) && ($trustedIngress || ($evidence['direction'] ?? null) === 'inbound')) {
            $call = $this->inbound('elevenlabs', $account, $evidence);
        }
        if ($call === null || Data::array($call->configuration)['agent_id'] !== ($evidence['agent'] ?? null)
            || (isset($evidence['direction']) && $evidence['direction'] !== $call->direction)) {
            return null;
        }

        foreach (['remote_id', 'sip_id'] as $id) {
            if (isset($evidence[$id], $call->{$id}) && $evidence[$id] !== $call->{$id}) {
                return null;
            }
        }

        return $call;
    }

    private function bySession(string $driver, string $account, string $remoteId): ?object
    {
        return DB::table('voice_calls')->where([
            'driver' => $driver,
            'account' => $account,
            'remote_id' => $remoteId,
        ])->first();
    }
}
