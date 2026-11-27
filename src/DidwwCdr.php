<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Support\CallLifecycle;
use Bramato\VoiceAgent\Support\Data;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class DidwwCdr
{
    public function __construct(
        private readonly VoiceConfigurationResolver $accounts,
        private readonly CallLifecycle $calls,
        private readonly UsageLedger $ledger,
    ) {}

    /** Accept the DIDWW CSV's account scope from an authorized operator or import job. */
    public function import(iterable $rows, string $account, string $direction): array
    {
        if (!in_array($direction, ['inbound', 'outbound'], true) || $this->accounts->account('carrier', $account) === null) {
            throw new InvalidArgumentException('Invalid DIDWW import scope.');
        }
        $counts = ['processed' => 0, 'unmatched' => 0, 'invalid' => 0];

        foreach ($rows as $row) {
            $result = DB::transaction(fn () => $this->record($row, $account, $direction), 3);
            $counts[$result]++;
        }

        return $counts;
    }

    private function record(array $row, string $account, string $direction): string
    {
        $sipId = Data::identifier($row['Call ID'] ?? null);
        $start = $this->date($row['Date/Time Start (UTC)'] ?? null);
        if ($sipId === null || $start === null) {
            return 'invalid';
        }
        $trunk = $row[$direction === 'inbound' ? 'Voice IN Trunk' : 'Voice OUT Trunk'] ?? null;
        $token = Data::identifier($row['P-Charge-Info'] ?? null, 64);
        $id = $token === null ? null : DB::table('voice_dial_attempts')->where('token', $token)->value('call_id');
        $query = DB::table('voice_calls')->where('direction', $direction);
        $candidates = $id === null ? (clone $query)->where('sip_id', $sipId)->get() : $query->where('id', $id)->get();
        $candidates = $candidates->filter(function (object $call) use ($account, $trunk): bool {
            $configuration = Data::array($call->configuration);
            $expectedTrunk = $configuration['carrier_trunk'] ?? null;

            return $configuration['carrier_account'] === $account && ($expectedTrunk === null || $trunk === $expectedTrunk);
        });
        if ($candidates->count() !== 1) {
            return 'unmatched';
        }

        $call = $candidates->first();
        $connected = $this->date($row['Date/Time Connect (UTC)'] ?? null);
        $ended = $this->date($row['Date/Time End (UTC)'] ?? null);
        $seconds = $this->integer($row['Call Duration (sec)'] ?? null);
        $billed = $this->integer($row['Billing Duration (sec)'] ?? null);
        $cost = $row['Charged (USD)'] ?? $row['Total (USD)'] ?? null;
        $status = match (true) {
            $connected !== null && $ended !== null => 'ended',
            $connected !== null => 'connected',
            (int) ($row['Disconnect Code'] ?? 0) === 486 => 'busy',
            in_array((int) ($row['Disconnect Code'] ?? 0), [408, 480], true) => 'no_answer',
            (int) ($row['Disconnect Code'] ?? 0) === 603 => 'rejected',
            default => null,
        };
        if ($status !== null) {
            $this->calls->apply($call->id, $status, [
                'sip_id' => $sipId,
                'connected_at' => $connected,
                'ended_at' => $ended,
                'seconds' => $seconds,
                'reason' => 'carrier_cdr',
            ]);
        }

        $remote = Data::key($direction, $sipId, $start->toDateTimeString(), (string) $trunk);
        $base = [
            'component' => 'carrier', 'provider' => 'didww', 'source' => 'didww_cdr',
            'remote_id' => $remote, 'status' => 'confirmed',
        ];
        if ($seconds !== null) {
            $this->ledger->record($call->id, $base + ['quantity' => $seconds, 'unit' => 'connected_seconds']);
        }
        $this->ledger->record($call->id, array_replace($base, [
            'quantity' => $billed,
            'unit' => 'billed_seconds',
            'status' => $billed === null && !is_numeric($cost) ? 'unavailable' : 'confirmed',
            'cost' => is_numeric($cost) ? $cost : null,
            'currency' => is_numeric($cost) ? 'USD' : null,
        ]));

        return 'processed';
    }

    private function date(mixed $value): ?Carbon
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}/D', $value)) {
            return null;
        }

        try {
            return Carbon::parse($value, 'UTC')->utc();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function integer(mixed $value): ?int
    {
        return (is_int($value) || is_string($value)) && ctype_digit((string) $value) ? (int) $value : null;
    }
}
