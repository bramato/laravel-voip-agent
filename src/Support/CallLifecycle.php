<?php

namespace Bramato\VoiceAgent\Support;

use Bramato\VoiceAgent\Events\BriefingConfirmationRequested;
use Bramato\VoiceAgent\Events\CallConnected;
use Bramato\VoiceAgent\Events\CallConfirmationRequested;
use Bramato\VoiceAgent\Events\CallEnded;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class CallLifecycle
{
    private const TERMINAL = ['ended', 'busy', 'no_answer', 'rejected', 'failed'];

    public function __construct(private readonly Notifications $notifications) {}

    public function apply(string $id, string $state, array $evidence = [], ?string $lease = null): void
    {
        DB::transaction(function () use ($id, $state, $evidence, $lease): void {
            $call = DB::table('voice_calls')->where('id', $id)->lockForUpdate()->first();
            if (!$call || ($lease !== null && $call->lease_token !== $lease)) {
                return;
            }
            $now = Data::now();
            $changes = $this->remoteIdentifiers($call, $evidence);
            if ($changes === null) {
                return;
            }

            if (in_array($call->status, self::TERMINAL, true)) {
                if (isset($evidence['connected_at']) && $call->connected_at === null && $call->status === 'ended') {
                    $changes['connected_at'] = $evidence['connected_at'];
                    event(new CallConnected($id, $call->tenant, $call->notification_id));
                }
                if (isset($evidence['ended_at']) && $call->status === 'ended') {
                    $changes['ended_at'] = $evidence['ended_at'];
                }
                if ($changes !== []) {
                    DB::table('voice_calls')->where('id', $id)->update($changes);
                }

                return;
            }
            if ($call->status === 'connected' && in_array($state, ['submitted', 'busy', 'no_answer', 'rejected', 'failed'], true)) {
                $state = 'connected';
            }

            $configuration = Data::array($call->configuration);
            $connectedAt = $evidence['connected_at'] ?? ($state === 'connected' ? $now : null);
            if ($connectedAt !== null && $call->connected_at === null) {
                $changes['connected_at'] = $connectedAt;
                $changes['deadline_at'] = Carbon::parse($connectedAt, 'UTC')->addSeconds($configuration['duration']);
                event(new CallConnected($id, $call->tenant, $call->notification_id));
            }

            if ($state === 'submitted' && $call->deadline_at === null) {
                $changes['deadline_at'] = $now->copy()->addSeconds(200);
            }
            if (in_array($state, self::TERMINAL, true)) {
                $changes['ended_at'] = $evidence['ended_at'] ?? $now;
                $changes['confirmation_expires_at'] = null;
                event(new CallEnded($id, $call->tenant, $call->notification_id));
                DB::table('voice_quota_reservations')->where('call_id', $id)->update([
                    'released_at' => $now,
                    'actual_seconds' => $evidence['seconds'] ?? match ($state) {
                        'busy', 'no_answer', 'rejected', 'failed' => 0,
                        default => $this->duration($call->connected_at ?? $connectedAt, $changes['ended_at']),
                    },
                ]);
                $this->finishNotification($call, $state, $configuration);
            }

            DB::table('voice_calls')->where('id', $id)->update($changes + [
                'status' => $state,
                'updated_at' => $now,
                'reason' => $evidence['reason'] ?? null,
            ]);
            if ($state === 'connected') {
                $this->offerConfirmation($id);
            }
        }, 3);
    }

    public function offerConfirmation(string $id, bool $allowSelf = false): void
    {
        DB::transaction(function () use ($id, $allowSelf): void {
            $call = DB::table('voice_calls')->where('id', $id)->lockForUpdate()->first();
            if (!$call || $call->notification_id === null || $call->remote_id === null
                || !in_array($call->status, ['submitted', 'connected'], true) || $call->confirmation_expires_at !== null) {
                return;
            }

            $notification = DB::table('voice_notifications')->where('id', $call->notification_id)->lockForUpdate()->first();
            $now = Data::now();
            $kinds = $allowSelf ? ['briefing', 'self'] : ['briefing'];
            if (!$notification || !in_array($notification->kind, $kinds, true) || $notification->status !== 'in_progress'
                || $notification->expires_at <= $now->toDateTimeString()) {
                return;
            }

            $expires = min(
                $now->copy()->addSeconds(config('voice-agent.confirmation_seconds'))->toDateTimeString(),
                $notification->expires_at,
            );
            DB::table('voice_calls')->where('id', $id)->update(['confirmation_expires_at' => $expires]);
            $this->notifications->update($notification->id, ['status' => 'awaiting_ack']);

            if ($notification->kind === 'briefing') {
                event(new BriefingConfirmationRequested($call->id, $call->tenant, $notification->id));
            } else {
                event(new CallConfirmationRequested($call->id, $call->tenant, $notification->id));
            }
        }, 3);
    }

    public function confirm(string $id, string $tenant, string $owner): bool
    {
        return DB::transaction(function () use ($id, $tenant, $owner): bool {
            $call = DB::table('voice_calls')->where(['id' => $id, 'tenant' => $tenant])->lockForUpdate()->first();
            $now = Data::now();
            if (!$call || !in_array($call->status, ['submitted', 'connected'], true)
                || $call->confirmation_expires_at === null || $call->confirmation_expires_at <= $now->toDateTimeString()) {
                return false;
            }

            $notification = DB::table('voice_notifications')->where([
                'id' => $call->notification_id,
                'tenant' => $tenant,
                'recipient' => $owner,
                'status' => 'awaiting_ack',
            ])->whereIn('kind', ['briefing', 'self'])->lockForUpdate()->first();
            if (!$notification) {
                return false;
            }

            if ($call->confirmed_at === null) {
                DB::table('voice_calls')->where('id', $id)->update(['confirmed_at' => $now]);
            }

            return true;
        }, 3);
    }

    private function remoteIdentifiers(object $call, array $evidence): ?array
    {
        $changes = [];
        foreach (['remote_id', 'sip_id'] as $key) {
            if (empty($evidence[$key])) {
                continue;
            }
            if ($call->{$key} !== null && $call->{$key} !== $evidence[$key]) {
                return null;
            }
            $changes[$key] = $evidence[$key];
        }

        return $changes;
    }

    private function duration(mixed $connectedAt, mixed $endedAt): ?int
    {
        if ($connectedAt === null) {
            return null;
        }

        return max(0, (int) Carbon::parse($connectedAt, 'UTC')->diffInSeconds(Carbon::parse($endedAt, 'UTC')));
    }

    private function finishNotification(object $call, string $status, array $snapshot): void
    {
        if ($call->notification_id === null) {
            return;
        }

        $notification = DB::table('voice_notifications')->where('id', $call->notification_id)->lockForUpdate()->first();
        if (!$notification || in_array($notification->status, ['acknowledged', 'completed', 'expired'], true)) {
            return;
        }

        $latest = DB::table('voice_dial_attempts')->where('notification_id', $notification->id)->orderByDesc('sequence')->first();
        if (!$latest || $latest->call_id !== $call->id) {
            return;
        }

        $now = Data::now();
        $retryAt = $now->copy()->addSeconds($snapshot['policy']['retry_delay_seconds']);
        if (in_array($status, ['busy', 'no_answer'], true) && $call->connected_at === null
            && $latest->sequence < $snapshot['policy']['max_attempts'] && $retryAt->toDateTimeString() < $notification->expires_at) {
            $this->notifications->update($notification->id, ['status' => 'pending', 'scheduled_at' => $retryAt]);
        } else {
            $this->notifications->update($notification->id, [
                'status' => $notification->kind !== 'briefing' && $status === 'ended' ? 'completed' : 'expired',
            ]);
        }
    }
}
