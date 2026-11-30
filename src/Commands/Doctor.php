<?php

namespace Bramato\VoiceAgent\Commands;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Setup\Installation;
use Bramato\VoiceAgent\Setup\SetupStore;
use Bramato\VoiceAgent\Support\Data;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class Doctor extends Command
{
    protected $signature = 'voice-agent:doctor';

    protected $description = 'Check voice agent configuration, storage and worker heartbeats without placing a call';

    public function handle(VoiceConfigurationResolver $accounts): int
    {
        try {
            [$lines, $wizardAccounts] = $this->lines(app(SetupStore::class));
        } catch (Throwable) {
            [$lines, $wizardAccounts] = [config('voice-agent.lines', []), []];
        }
        $checks = $this->checkConfiguration($accounts, $lines);
        $checks['database migrations'] = $this->probe(fn () => array_reduce([
            'voice_calls', 'voice_events', 'voice_notifications', 'voice_tool_runs', 'voice_usage', 'voice_charge_events',
        ], fn (bool $ready, string $table) => $ready && DB::getSchemaBuilder()->hasTable($table), true));
        $checks['Redis'] = $this->probe(fn () => (bool) Redis::connection(config('voice-agent.redis_connection'))->ping());
        $checks['application encryption'] = $this->probe(fn () => app('encrypter')->encryptString('voice-agent') !== '');
        $checks['general queue worker'] = $this->heartbeat('worker:'.config('voice-agent.queue'));
        $checks['scheduler'] = $this->heartbeat('scheduler-heartbeat');

        $voiceIds = array_filter(array_unique([
            config('voice-agent.lines', []) !== [] ? config('voice-agent.default_voice_account') : null,
            ...$wizardAccounts,
            ...array_column(array_column($lines, 'ingress'), 'account'),
            ...array_column(config('voice-agent.tenants', []), 'voice_account'),
        ]));
        if (array_filter($voiceIds, fn (string $id) => ($accounts->account('voice', $id)['driver'] ?? null) === 'openai_live')) {
            $checks['OpenAI inbound queue worker'] = $this->heartbeat('worker:'.config('voice-agent.inbound_queue'));
            $checks['OpenAI sideband listener'] = $this->heartbeat('sideband-heartbeat');
        }

        foreach ($checks as $name => $passed) {
            $this->line(($passed ? 'OK' : 'FAIL').' '.$name);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }

    private function lines(SetupStore $setups): array
    {
        $lines = config('voice-agent.lines', []);
        $accounts = [];
        foreach ($setups->installations() as $row) {
            $setup = new Installation($row, $setups->decode($row));
            $lines[$setup->alias('line')] = $setup->line();
            $accounts[] = $setup->alias('voice');
        }

        return [$lines, $accounts];
    }

    private function checkConfiguration(VoiceConfigurationResolver $accounts, array $lines): array
    {
        $checks = [];
        $checks['configured lines'] = $lines !== [];
        foreach (array_values($lines) as $index => $line) {
            $ingress = $line['ingress'] ?? [];
            $carrierId = $line['carrier_account'] ?? config('voice-agent.default_carrier_account');
            $carrier = $carrierId === null ? null : $accounts->account('carrier', $carrierId);
            $account = isset($ingress['account']) ? $accounts->account('voice', $ingress['account']) : null;

            $valid = $carrier !== null
                && (!($line['outbound'] ?? false) || Data::phone($line['caller_id'] ?? null) !== null)
                && (!($line['inbound'] ?? false)
                    || ($account !== null && ($account['driver'] ?? null) === ($ingress['driver'] ?? null)
                        && !empty($account['webhook_secret']) && !empty($account['api_key'])));
            $checks['line '.($index + 1)] = $valid;
        }

        return $checks;
    }

    private function heartbeat(string $suffix): bool
    {
        return $this->probe(fn () => Cache::store(config('voice-agent.cache_store'))->has('voice-agent:'.$suffix));
    }

    private function probe(callable $test): bool
    {
        try {
            return $test();
        } catch (Throwable) {
            return false;
        }
    }
}
