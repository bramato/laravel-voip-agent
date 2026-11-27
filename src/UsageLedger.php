<?php

namespace Bramato\VoiceAgent;

use Bramato\VoiceAgent\Contracts\VoiceConfigurationResolver;
use Bramato\VoiceAgent\Events\ChargeConfirmed;
use Bramato\VoiceAgent\Support\Data;
use Bramato\VoiceAgent\Support\Notifications;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class UsageLedger
{
    public function __construct(
        private readonly Notifications $notifications,
        private readonly VoiceConfigurationResolver $configuration,
    ) {}

    /**
     * Record a provider total or item. The producer establishes evidence before marking it confirmed.
     * Monetary values are persisted without binary floating-point arithmetic.
     */
    public function record(string $callId, array $usage): void
    {
        DB::transaction(function () use ($callId, $usage): void {
            $call = DB::table('voice_calls')->where('id', $callId)->first();
            if (!$call) {
                return;
            }
            foreach ($this->allocation($call, $usage) as $tenant => $amount) {
                $this->notifications->lockTenant($tenant);
                $this->recordAllocation($call, $tenant, $usage, $amount);
            }
        }, 3);
    }

    public function observeElevenLabs(string $call, array $evidence): void
    {
        if (empty($evidence['remote_id']) || ($evidence['state'] ?? null) !== 'ended') {
            return;
        }
        $this->record($call, [
            'component' => 'voice', 'provider' => 'elevenlabs', 'source' => 'elevenlabs_conversation',
            'remote_id' => $evidence['remote_id'], 'status' => isset($evidence['seconds']) ? 'confirmed' : 'unavailable',
            'quantity' => $evidence['seconds'] ?? null, 'unit' => 'seconds',
            'cost' => $evidence['cost'] ?? null, 'currency' => $evidence['currency'] ?? null,
        ]);
        if (isset($evidence['credits'])) {
            $this->record($call, [
                'component' => 'voice', 'provider' => 'elevenlabs', 'source' => 'elevenlabs_credits',
                'remote_id' => $evidence['remote_id'], 'status' => 'confirmed',
                'quantity' => $evidence['credits'], 'unit' => 'credits',
            ]);
        }
    }

    public function summary(string $tenant, DateTimeInterface $start, DateTimeInterface $end): array
    {
        $totals = [];
        foreach ($this->export($tenant, $start, $end) as $row) {
            $key = implode(':', [$row['component'], $row['unit'], $row['status'], $row['vendor_currency'], $row['customer_currency']]);
            $totals[$key] ??= array_intersect_key($row, array_flip([
                'component', 'unit', 'status', 'vendor_currency', 'customer_currency',
            ])) + ['quantity' => null, 'vendor_cost' => null, 'customer_price' => null];
            foreach (['quantity', 'vendor_cost', 'customer_price'] as $column) {
                if ($row[$column] !== null) {
                    $totals[$key][$column] = bcadd($totals[$key][$column] ?? '0', $this->amount($row[$column], 8) ?? '0', 8);
                }
            }
        }

        return array_values($totals);
    }

    public function export(string $tenant, DateTimeInterface $start, DateTimeInterface $end): iterable
    {
        foreach ($this->period($tenant, $start, $end)->orderBy('id')->cursor() as $row) {
            yield (array) $row;
        }
    }

    public function close(string $tenant, DateTimeInterface $start, DateTimeInterface $end): array
    {
        return DB::transaction(function () use ($tenant, $start, $end): array {
            $query = $this->period($tenant, $start, $end);
            $this->notifications->lockTenant($tenant);
            $range = ['tenant' => $tenant, 'starts_at' => $this->utc($start), 'ends_at' => $this->utc($end)];
            $period = DB::table('voice_usage_periods')->where($range)->first();
            if ($period) {
                return Data::array($period->snapshot);
            }

            $id = Data::id();
            $this->recordPeriodFees($tenant, $id, $start, $end);
            $snapshot = [
                'id' => $id,
                'starts_at' => $range['starts_at'],
                'ends_at' => $range['ends_at'],
                'totals' => $this->summary($tenant, $start, $end),
                'rows' => $query->count(),
            ];
            DB::table('voice_usage_periods')->insert($range + [
                'id' => $id, 'snapshot' => Data::json($snapshot), 'created_at' => Data::now(),
            ]);

            return $snapshot;
        }, 3);
    }

    public function dispatchCharges(): void
    {
        $lock = \Illuminate\Support\Facades\Cache::store(config('voice-agent.cache_store'))->lock('voice-agent:billing-dispatch', 55);
        if (!$lock->get()) {
            return;
        }

        try {
            foreach (DB::table('voice_charge_events')->whereNull('dispatched_at')->orderBy('id')->limit(250)->get() as $item) {
                event(new ChargeConfirmed($item->id, $item->tenant, $item->usage_id, $item->kind, $item->currency, (string) $item->amount));
                DB::table('voice_charge_events')->where('id', $item->id)->update(['dispatched_at' => Data::now()]);
            }
        } finally {
            $lock->release();
        }
    }

    private function allocation(object $call, array $usage): array
    {
        $cost = $this->amount($usage['cost'] ?? null, 8);
        $quantity = $this->amount($usage['quantity'] ?? null, 6);
        $amount = ['cost' => $cost, 'quantity' => $quantity];
        $platform = config('voice-agent.platform_tenant');
        $config = Data::array($call->configuration);
        if ($usage['attribute_at_observation'] ?? false) {
            $first = DB::table('voice_usage')->where([
                'call_id' => $call->id, 'component' => $usage['component'], 'source' => $usage['source'],
                'remote_id' => $usage['remote_id'], 'unit' => $usage['unit'],
            ])->value('tenant');

            return [$first ?? $call->tenant => $amount];
        }
        if ($call->direction !== 'inbound' || !$config['shared'] || $call->tenant === $platform) {
            return [$call->tenant => $amount];
        }

        if (!$call->routed_at || !$call->connected_at || !$call->ended_at) {
            return [$platform => $amount];
        }

        $start = Carbon::parse($call->connected_at, 'UTC');
        $end = Carbon::parse($call->ended_at, 'UTC');
        $route = Carbon::parse($call->routed_at, 'UTC');
        $total = max(0, (int) $start->diffInSeconds($end));
        if ($total === 0) {
            return [$platform => $amount];
        }

        $tenantSeconds = min($total, max(0, (int) $route->diffInSeconds($end)));
        $tenant = [
            'cost' => $this->prorate($cost, $tenantSeconds, $total, 8),
            'quantity' => $this->prorate($quantity, $tenantSeconds, $total, 6),
        ];

        return [
            $platform => [
                'cost' => $cost === null ? null : bcsub($cost, $tenant['cost'], 8),
                'quantity' => $quantity === null ? null : bcsub($quantity, $tenant['quantity'], 6),
            ],
            $call->tenant => $tenant,
        ];
    }

    private function recordAllocation(object $call, string $tenant, array $usage, array $amount): void
    {
        $component = $usage['component'];
        $config = Data::array($call->configuration);
        $account = $usage['account'] ?? $config[$component.'_account'] ?? $config['voice_account'];
        $key = Data::key($call->id, $tenant, $component, $account, $usage['source'], $usage['remote_id'], $usage['unit']);
        $existing = DB::table('voice_usage')->where('dedupe_key', $key)->lockForUpdate()->first();
        if ($existing && $existing->status === 'confirmed' && $usage['status'] !== 'confirmed') {
            return;
        }
        $id = $existing->id ?? Data::id();
        $observed = $existing->observed_at ?? $call->created_at;
        $tariff = $tenant === $call->tenant ? $config['tariff'] : [];
        if ($existing && $existing->status === $usage['status']
            && $this->amount($existing->quantity, 6) === $amount['quantity']
            && $this->amount($existing->vendor_cost, 8) === $amount['cost']
            && $existing->vendor_currency === ($usage['currency'] ?? null)) {
            return;
        }
        $price = $this->price($tenant, $id, $tariff, $config, $usage, $amount['quantity'], $observed);
        $vendorCurrency = isset($usage['currency']) && preg_match('/^[A-Z]{3}$/D', $usage['currency']) ? $usage['currency'] : null;
        $now = Data::now();
        DB::table('voice_usage')->updateOrInsert(['dedupe_key' => $key], [
            'id' => $id, 'call_id' => $call->id, 'tenant' => $tenant, 'profile' => $config['profile'],
            'component' => $component, 'provider' => $usage['provider'], 'account' => $account,
            'source' => $usage['source'], 'remote_id' => $usage['remote_id'], 'status' => $usage['status'],
            'quantity' => $amount['quantity'], 'unit' => $usage['unit'],
            'vendor_currency' => $vendorCurrency, 'vendor_cost' => $vendorCurrency === null ? null : $amount['cost'],
            'customer_currency' => $price['currency'], 'customer_price' => $price['amount'],
            'included_seconds' => $price['included_seconds'], 'tariff_version' => $tariff['version'] ?? null,
            'observed_at' => $observed, 'created_at' => $existing->created_at ?? $now, 'updated_at' => $now,
        ]);

        if ($price['currency'] !== null) {
            $this->charge($id, $tenant, $price['currency'], $price['amount'], $existing, $observed);
        }
    }

    private function price(string $tenant, string $id, array $tariff, array $config, array $usage, ?string $quantity, string $observed): array
    {
        $noCharge = ['amount' => null, 'currency' => null, 'included_seconds' => 0];
        $component = $usage['component'];
        $currency = $tariff['currency'] ?? '';
        $payer = $usage['source'] === 'live_responses' ? 'voice' : $component;
        $rate = $tariff['rates'][$component][$usage['unit']] ?? null;
        if ($quantity === null || $usage['status'] !== 'confirmed' || !preg_match('/^[A-Z]{3}$/D', $currency)
            || in_array($payer, $config['byok'], true) || $this->amount($rate, 8) === null) {
            return $noCharge;
        }

        $included = 0;
        if ($component === 'carrier' && $usage['unit'] === 'billed_seconds' && !empty($tariff['included_seconds'])) {
            $month = Carbon::parse($observed, 'UTC')->setTimezone($config['policy']['timezone'])->startOfMonth();
            $used = $this->period($tenant, $month, $month->copy()->addMonth())
                ->where('id', '!=', $id)->where('tariff_version', $tariff['version'])->sum('included_seconds');
            $included = min((int) $quantity, max(0, (int) $tariff['included_seconds'] - (int) $used));
        }

        return [
            'amount' => bcmul(bcsub($quantity, (string) $included, 6), $this->amount($rate, 8), 8),
            'currency' => $currency,
            'included_seconds' => $included,
        ];
    }

    private function recordPeriodFees(string $tenant, string $id, DateTimeInterface $start, DateTimeInterface $end): void
    {
        $tariff = $this->configuration->settings($tenant)['tariff'] ?? [];
        $currency = $tariff['currency'] ?? '';
        if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
            return;
        }

        foreach ($tariff['fixed_fees'] ?? [] as $name => $value) {
            $fee = $this->amount($value, 8);
            if ($fee === null || bccomp($fee, '0', 8) <= 0) {
                continue;
            }

            $usageId = Data::id();
            $now = Data::now();
            DB::table('voice_usage')->insert([
                'id' => $usageId, 'dedupe_key' => Data::key($tenant, $this->utc($start), $this->utc($end), (string) $name),
                'call_id' => $id, 'tenant' => $tenant, 'profile' => 'application',
                'component' => 'application', 'provider' => 'application', 'account' => 'application',
                'source' => 'period_fee', 'remote_id' => (string) $name, 'status' => 'confirmed',
                'quantity' => 1, 'unit' => 'period', 'customer_currency' => $currency, 'customer_price' => $fee,
                'tariff_version' => $tariff['version'] ?? null, 'observed_at' => $this->utc($start),
                'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->charge($usageId, $tenant, $currency, $fee, null, $this->utc($start));
        }
    }

    private function charge(string $usageId, string $tenant, string $currency, string $amount, ?object $previous, string $observed): void
    {
        $delta = bcsub($amount, (string) ($previous->customer_price ?? 0), 8);
        if (bccomp($delta, '0', 8) === 0) {
            return;
        }
        $closed = DB::table('voice_usage_periods')->where('tenant', $tenant)
            ->where('starts_at', '<=', $observed)->where('ends_at', '>', $observed)->exists();
        DB::table('voice_charge_events')->insert([
            'id' => Data::id(), 'usage_id' => $usageId, 'tenant' => $tenant, 'currency' => $currency,
            'kind' => $closed || $previous?->customer_price !== null ? 'adjustment' : 'charge',
            'amount' => $delta, 'created_at' => Data::now(),
        ]);
    }

    private function period(string $tenant, DateTimeInterface $start, DateTimeInterface $end): Builder
    {
        if ($start >= $end) {
            throw new InvalidArgumentException('Invalid voice usage period.');
        }

        return DB::table('voice_usage')->where('tenant', $tenant)
            ->where('observed_at', '>=', $this->utc($start))->where('observed_at', '<', $this->utc($end));
    }

    private function utc(DateTimeInterface $date): string
    {
        return Carbon::instance($date)->utc()->toDateTimeString();
    }

    private function prorate(?string $amount, int $seconds, int $total, int $scale): ?string
    {
        return $amount === null ? null : bcdiv(bcmul($amount, (string) $seconds, $scale), (string) $total, $scale);
    }

    private function amount(mixed $value, int $scale): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $value = number_format($value, $scale, '.', '');
        }

        return (is_string($value) || is_int($value)) && preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,12})?$/D', (string) $value)
            ? bcadd((string) $value, '0', $scale)
            : null;
    }
}
