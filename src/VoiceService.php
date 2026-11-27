<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Contracts\TenantResolver;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\Notifications;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

final class VoiceService
{
    public function __construct(
        private readonly Notifications $notifications,
        private readonly TenantResolver $scope,
        private readonly UsageLedger $ledger,
    ) {}

    public function requestOwnerBriefing(string|int $ownerId, array $messageIds, string $idempotencyKey): string
    {
        return $this->request('briefing', (string) $ownerId, 'owner_briefing', $messageIds, $idempotencyKey);
    }

    public function requestSelfCall(string $agentId, string|int $userId, string $idempotencyKey): string
    {
        return $this->request('self', (string) $userId, $agentId, [], $idempotencyKey);
    }

    public function requestContactCall(string $agentId, string|int $contactId, string $idempotencyKey): string
    {
        return $this->request('contact', (string) $contactId, $agentId, [], $idempotencyKey);
    }

    public function status(string $requestId): ?array
    {
        $tenant = $this->scope->tenant();
        $actor = $this->scope->actor();
        $request = DB::table('voice_notifications')->where(['id' => $requestId, 'tenant' => $tenant])->first();
        if (!$request || $actor === null || !$this->scope->mayDial($tenant, $actor, $request->kind, $request->recipient, $request->profile)) {
            return null;
        }

        return [
            'id' => $request->id,
            'kind' => $request->kind,
            'status' => $request->status,
            'calls' => DB::table('voice_calls')->where('notification_id', $request->id)->orderBy('id')->get([
                'id', 'status', 'reason', 'connected_at', 'ended_at', 'confirmation_expires_at', 'confirmed_at',
            ])->map(fn (object $call) => (array) $call)->all(),
        ];
    }

    public function message(string $id): ?array
    {
        $tenant = $this->scope->tenant();
        $actor = $this->scope->actor();
        $message = DB::table('voice_messages')->where(['id' => $id, 'tenant' => $tenant])->first();
        if (!$message || $actor === null
            || ($message->owner !== $actor && Gate::denies('voice-agent.read-message', [$tenant, $id]))) {
            return null;
        }

        return Data::array(Crypt::decryptString($message->content)) + [
            'id' => $id, 'urgent' => (bool) $message->urgent, 'acknowledged_at' => $message->acknowledged_at,
        ];
    }

    public function usageSummary(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->ledger->summary($this->billingTenant(), $start, $end);
    }

    public function exportUsage(DateTimeInterface $start, DateTimeInterface $end): iterable
    {
        return $this->ledger->export($this->billingTenant(), $start, $end);
    }

    public function closeUsagePeriod(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return $this->ledger->close($this->billingTenant(), $start, $end);
    }

    private function request(string $kind, string $recipient, string $profile, array $messages, string $key): string
    {
        $tenant = $this->scope->tenant();
        $actor = $this->scope->actor();
        if ($actor === null || ($kind === 'self' && $actor !== $recipient)
            || !$this->scope->mayDial($tenant, $actor, $kind, $recipient, $profile)) {
            throw new AuthorizationException;
        }

        return $this->notifications->schedule($tenant, $kind, $recipient, $profile, $messages, $key);
    }

    private function billingTenant(): string
    {
        $tenant = $this->scope->tenant();
        if ($this->scope->actor() === null || Gate::denies('voice-agent.billing', $tenant)) {
            throw new AuthorizationException;
        }

        return $tenant;
    }
}
