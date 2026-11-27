<?php

namespace Bramato\VoiceAgent\Support;

use Illuminate\Support\Collection;

final class VoiceAgentFake
{
    private array $requests = [];

    public function requestOwnerBriefing(string|int $ownerId, array $messageIds, string $idempotencyKey): string
    {
        return $this->record('briefing', (string) $ownerId, 'owner_briefing', $messageIds, $idempotencyKey);
    }

    public function requestSelfCall(string $agentId, string|int $userId, string $idempotencyKey): string
    {
        return $this->record('self', (string) $userId, $agentId, [], $idempotencyKey);
    }

    public function requestContactCall(string $agentId, string|int $contactId, string $idempotencyKey): string
    {
        return $this->record('contact', (string) $contactId, $agentId, [], $idempotencyKey);
    }

    public function status(string $requestId): ?array
    {
        return $this->requests()->firstWhere('id', $requestId);
    }

    public function requests(): Collection
    {
        return collect(array_values($this->requests));
    }

    private function record(string $kind, string $recipient, string $profile, array $messageIds, string $key): string
    {
        return ($this->requests[$key] ??= [
            'id' => Data::id(),
            'kind' => $kind,
            'recipient' => $recipient,
            'profile' => $profile,
            'messages' => $messageIds,
            'status' => 'pending',
        ])['id'];
    }
}
