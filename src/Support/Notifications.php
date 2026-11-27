<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Jobs\DialNotification;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class Notifications
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly VoiceConfigurationResolver $accounts,
    ) {}

    public function schedule(string $tenant, string $kind, string $recipient, string $profile, array $messages, string $key): string
    {
        if ($key === '' || strlen($key) > 255 || $recipient === '' || strlen($recipient) > 128) {
            throw new InvalidArgumentException('Invalid call request.');
        }
        foreach ($messages as $message) {
            if (!is_string($message) || strlen($message) !== 26) {
                throw new InvalidArgumentException('Invalid message ID.');
            }
        }
        $messages = array_values(array_unique($messages));
        sort($messages);
        $key = Data::key($tenant, $key);
        $hash = Data::key($kind, $recipient, $profile, ...$messages);

        return DB::transaction(function () use ($tenant, $kind, $recipient, $profile, $messages, $key, $hash): string {
            $existing = DB::table('voice_notifications')->where('request_key', $key)->first();
            if ($existing) {
                return $this->existing($existing, $hash);
            }

            if ($kind === 'briefing') {
                $count = DB::table('voice_messages')->where(['tenant' => $tenant, 'owner' => $recipient])
                    ->whereIn('id', $messages)->whereNull('acknowledged_at')->count();
                if ($count === 0 || $count !== count($messages)) {
                    throw new DomainException('The briefing requires unread messages belonging to its recipient.');
                }
            }

            $snapshot = $this->configuration->resolve($tenant, $profile, $kind);
            if ($this->accounts->recipient($tenant, $kind, $recipient) === null) {
                throw new DomainException('The recipient requires an authorized verified number.');
            }

            $now = Data::now();
            $id = Data::id();
            $inserted = DB::table('voice_notifications')->insertOrIgnore([
                'id' => $id,
                'tenant' => $tenant,
                'recipient' => $recipient,
                'kind' => $kind,
                'profile' => $profile,
                'request_key' => $key,
                'request_hash' => $hash,
                'message_ids' => Data::json($messages),
                'configuration' => Data::json($snapshot),
                'status' => 'pending',
                'scheduled_at' => $now,
                'expires_at' => $now->copy()->addSeconds($snapshot['policy']['expires_after_seconds']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (!$inserted) {
                return $this->existing(DB::table('voice_notifications')->where('request_key', $key)->lockForUpdate()->firstOrFail(), $hash);
            }

            $this->dispatch($id);

            return $id;
        }, 3);
    }

    public function dispatch(string $id): void
    {
        DialNotification::dispatch($id)->onConnection(config('voice-agent.queue_connection'))
            ->onQueue(config('voice-agent.queue'))->afterCommit();
    }

    /** Claim and durably reserve a single remote submission before performing any HTTP. */
    public function claim(string $id): ?object
    {
        $tenant = DB::table('voice_notifications')->where('id', $id)->value('tenant');
        if ($tenant === null) {
            return null;
        }

        return DB::transaction(function () use ($tenant, $id): ?object {
            if (config('voice-agent.global_concurrent_limit') !== null) {
                $this->lockTenant(':voice-agent:global');
                if (DB::table('voice_quota_reservations')->whereNull('released_at')->count() >= config('voice-agent.global_concurrent_limit')) {
                    return null;
                }
            }
            $this->lockTenant($tenant);
            $request = DB::table('voice_notifications')->where('id', $id)->lockForUpdate()->first();
            $now = Data::now();
            if (!$request || $request->status !== 'pending' || $request->scheduled_at > $now->toDateTimeString()) {
                return null;
            }
            if ($request->expires_at <= $now->toDateTimeString()) {
                $this->update($id, ['status' => 'expired']);

                return null;
            }
            if (!config('voice-agent.outbound_enabled')) {
                return null;
            }

            $snapshot = Data::array($request->configuration);
            $policy = $this->configuration->policy($tenant);
            $local = $now->copy()->setTimezone($policy['timezone']);
            if (!$this->withinWindow($local, $policy)) {
                return null;
            }

            $active = DB::table('voice_quota_reservations')->whereNull('released_at');
            $today = DB::table('voice_quota_reservations')->where('tenant', $tenant)->where('local_day', $local->toDateString());
            $groupBusy = DB::table('voice_notifications')->where(['tenant' => $tenant, 'recipient' => $request->recipient])
                ->whereIn('status', ['in_progress', 'awaiting_ack'])->where('id', '!=', $id)->exists();
            if ($groupBusy || (clone $active)->where('tenant', $tenant)->count() >= $policy['concurrent_limit']
                || (clone $today)->count() >= $policy['daily_limit']) {
                return null;
            }

            if (isset($policy['daily_seconds_limit'])) {
                $used = (clone $today)->selectRaw('COALESCE(SUM(COALESCE(actual_seconds, seconds)), 0) AS used_seconds')->value('used_seconds');
                if ($used + $snapshot['duration'] > $policy['daily_seconds_limit']) {
                    return null;
                }
            }

            $budget = $policy['daily_budget'] ?? null;
            $currency = null;
            $reservedAmount = null;
            if ($budget !== null) {
                $currency = $budget['currency'] ?? '';
                $reservedAmount = (string) ($budget['per_attempt'] ?? '');
                $limit = (string) ($budget['amount'] ?? '');
                if (!preg_match('/^[A-Z]{3}$/D', $currency) || !$this->money($reservedAmount) || !$this->money($limit)
                    || bccomp($reservedAmount, '0', 8) <= 0) {
                    return null;
                }
                $reserved = (clone $today)->where('budget_currency', $currency)->sum('reserved_amount');
                $reserved = is_float($reserved) ? number_format($reserved, 8, '.', '') : (string) $reserved;
                if (bccomp(bcadd($reserved, $reservedAmount, 8), $limit, 8) > 0) {
                    return null;
                }
            }

            $number = $this->accounts->recipient($tenant, $request->kind, $request->recipient);
            $line = $this->accounts->line($snapshot['line']);
            if ($number === null || !($line['outbound'] ?? false) || ($line['caller_id'] ?? null) !== $snapshot['caller_id']
                || (isset($line['tenant']) && $line['tenant'] !== $tenant)
                || ($request->kind === 'contact' && (!($line['third_party'] ?? false) || ($line['tenant'] ?? null) !== $tenant))) {
                $this->update($id, ['status' => 'expired']);

                return null;
            }

            if ($request->kind === 'briefing' && !DB::table('voice_messages')
                ->where(['tenant' => $tenant, 'owner' => $request->recipient])->whereNull('acknowledged_at')
                ->whereIn('id', Data::array($request->message_ids))->exists()) {
                $this->update($id, ['status' => 'expired']);

                return null;
            }

            $sequence = 1 + (int) DB::table('voice_dial_attempts')->where('notification_id', $id)->max('sequence');
            if ($sequence > min($policy['max_attempts'], $snapshot['policy']['max_attempts'])) {
                $this->update($id, ['status' => 'expired']);

                return null;
            }

            $call = [
                'id' => Data::id(),
                'notification_id' => $id,
                'tenant' => $tenant,
                'driver' => $snapshot['driver'],
                'account' => $snapshot['voice_account'],
                'line' => $snapshot['line'],
                'direction' => 'outbound',
                'status' => 'submitting',
                'configuration' => $request->configuration,
                'caller' => Crypt::encryptString($snapshot['caller_id']),
                'destination' => Crypt::encryptString($number),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            DB::table('voice_calls')->insert($call);
            DB::table('voice_quota_reservations')->insert([
                'call_id' => $call['id'],
                'tenant' => $tenant,
                'local_day' => $local->toDateString(),
                'seconds' => $snapshot['duration'],
                'budget_currency' => $currency,
                'reserved_amount' => $reservedAmount,
            ]);
            $token = bin2hex(random_bytes(24));
            DB::table('voice_dial_attempts')->insert([
                'id' => Data::id(),
                'call_id' => $call['id'],
                'notification_id' => $id,
                'sequence' => $sequence,
                'token' => $token,
                'sent_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->update($id, ['status' => 'in_progress']);

            return (object) ($call + ['token' => $token]);
        }, 3);
    }

    public function update(string $id, array $attributes): void
    {
        DB::table('voice_notifications')->where('id', $id)->update($attributes + ['updated_at' => Data::now()]);
    }

    public function lockTenant(string $tenant): void
    {
        DB::table('voice_quota_guards')->insertOrIgnore(['tenant' => $tenant]);
        DB::table('voice_quota_guards')->where('tenant', $tenant)->lockForUpdate()->first();
    }

    private function withinWindow(Carbon $local, array $policy): bool
    {
        $time = $local->format('H:i');
        if ($policy['start'] < $policy['end']) {
            return $time >= $policy['start'] && $time < $policy['end'];
        }
        if ($policy['start'] === $policy['end']) {
            return false;
        }

        return $time >= $policy['start'] || $time < $policy['end'];
    }

    private function money(string $amount): bool
    {
        return (bool) preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,8})?$/D', $amount);
    }

    private function existing(object $request, string $hash): string
    {
        if (!hash_equals($request->request_hash, $hash)) {
            throw new DomainException('The idempotency key already identifies another call request.');
        }

        return $request->id;
    }
}
