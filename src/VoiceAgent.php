<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Support\VoiceAgentFake;
use Illuminate\Support\Facades\Facade;

/**
 * @method static string requestOwnerBriefing(string|int $ownerId, array $messageIds, string $idempotencyKey)
 * @method static string requestSelfCall(string $agentId, string|int $userId, string $idempotencyKey)
 * @method static string requestContactCall(string $agentId, string|int $contactId, string $idempotencyKey)
 * @method static ?array message(string $id)
 * @method static array closeUsagePeriod(\DateTimeInterface $start, \DateTimeInterface $end)
 * @method static ?array status(string $requestId)
 * @method static array usageSummary(\DateTimeInterface $start, \DateTimeInterface $end)
 * @method static iterable exportUsage(\DateTimeInterface $start, \DateTimeInterface $end)
 */
final class VoiceAgent extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return VoiceService::class;
    }

    public static function fake(): VoiceAgentFake
    {
        static::swap($fake = new VoiceAgentFake);

        return $fake;
    }
}
