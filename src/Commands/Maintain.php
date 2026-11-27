<?php

namespace Bramato\VoiceAgent\Commands;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Jobs\ReconcileCall;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Configuration;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\Inbox;
use Bramato\VoiceAgent\Support\Notifications;
use Bramato\VoiceAgent\UsageLedger;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class Maintain extends Command
{
    protected $signature = 'voice-agent:maintain';

    protected $description = 'Recover queued work, schedule digests and reconcile call records';

    public function handle(Notifications $notifications, Inbox $inbox, CallLifecycle $calls, UsageLedger $ledger): int
    {
        $now = Data::now();
        DB::table('voice_notifications')->where('status', 'pending')->where('expires_at', '<=', $now)
            ->update(['status' => 'expired', 'updated_at' => $now]);
        foreach (DB::table('voice_notifications')->where('status', 'pending')->where('scheduled_at', '<=', $now)
            ->where('expires_at', '>', $now)->orderBy('scheduled_at')->limit(500)->pluck('id') as $id) {
            $notifications->dispatch($id);
        }

        foreach (DB::table('voice_events')->whereIn('outcome', ['pending', 'unmatched'])
            ->where('received_at', '>', $now->copy()->subDay())
            ->where(fn ($query) => $query->whereNull('processed_at')->orWhere('processed_at', '<=', $now->copy()->subMinute()))
            ->orderBy('received_at')->limit(250)->get(['id', 'driver']) as $event) {
            $inbox->dispatch($event->id, $event->driver);
        }

        $timeout = max(config('voice-agent.dial_timeout_seconds'), config('voice-agent.inbound_accept_seconds')) + 5;
        foreach (DB::table('voice_calls')->whereIn('status', ['submitting', 'accepting'])
            ->where('updated_at', '<=', $now->copy()->subSeconds($timeout))->limit(250)->get(['id', 'status']) as $call) {
            DB::table('voice_calls')->where(['id' => $call->id, 'status' => $call->status])->update([
                'status' => 'unknown',
                'reason' => $call->status === 'accepting' ? 'acceptance_ambiguous' : 'submission_ambiguous',
                'updated_at' => $now,
            ]);
        }

        foreach (DB::table('voice_calls')->where(['driver' => 'elevenlabs'])->whereIn('status', ['submitted', 'connected', 'unknown'])
            ->whereNotNull('remote_id')->where('created_at', '>', $now->copy()->subDays(7))
            ->where(fn ($query) => $query->whereNull('reconciled_at')->orWhere('reconciled_at', '<=', $now->copy()->subMinute()))
            ->orderBy('reconciled_at')->limit(250)->pluck('id') as $id) {
            ReconcileCall::dispatch($id)->onConnection(config('voice-agent.queue_connection'))->onQueue(config('voice-agent.queue'));
        }

        $this->digests($notifications, app(Configuration::class), app(VoiceConfigurationResolver::class));
        $ledger->dispatchCharges();
        $this->retention();
        Cache::store(config('voice-agent.cache_store'))->put('voice-agent:scheduler-heartbeat', $now->timestamp, 150);

        return self::SUCCESS;
    }

    private function digests(Notifications $notifications, Configuration $configuration, VoiceConfigurationResolver $accounts): void
    {
        if (!config('voice-agent.outbound_enabled')) {
            return;
        }

        foreach ($accounts->tenants() as $tenant) {
            $policy = $configuration->policy($tenant);
            $now = Data::now()->setTimezone($policy['timezone']);
            if ($policy['digest_at'] === null || $now->format('H:i') < $policy['digest_at']) {
                continue;
            }

            $messages = DB::table('voice_messages')->where('tenant', $tenant)
                ->whereNotNull('owner')->whereNull('acknowledged_at')->orderBy('created_at')->get(['id', 'owner']);
            foreach ($messages->groupBy('owner') as $owner => $group) {
                try {
                    $notifications->schedule(
                        $tenant, 'briefing', (string) $owner, 'owner_briefing', $group->take(20)->pluck('id')->all(),
                        Data::key('digest', (string) $owner, $now->toDateString()),
                    );
                } catch (DomainException) {
                    // A prior digest or an unverified recipient requires no new request.
                }
            }
        }
    }

    private function retention(): void
    {
        $cutoff = Data::now()->subDays(max(1, (int) config('voice-agent.retention_days')));
        DB::table('voice_events')->where('received_at', '<', $cutoff)->whereNotIn('outcome', ['pending'])->delete();
        DB::table('voice_tool_runs')->where('created_at', '<', $cutoff)->delete();
        DB::table('voice_messages')->where('created_at', '<', $cutoff)->delete();
        DB::table('voice_calls')->where('ended_at', '<', $cutoff)->delete();
        DB::table('voice_notifications')->where('expires_at', '<', $cutoff)
            ->whereIn('status', ['acknowledged', 'completed', 'expired'])->delete();
    }
}
