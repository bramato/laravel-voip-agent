<?php

namespace Bramato\VoiceAgent\Setup;

use Bramato\VoiceAgent\Support\Data;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SetupStore
{
    private bool $installed = false;

    public function installed(): bool
    {
        return $this->installed || ($this->installed = Schema::hasTable('voice_agent_setups'));
    }

    public function draft(string $tenant): object
    {
        $now = Data::now();
        $row = $this->query()->where('tenant', $tenant)->first();
        if ($row === null) {
            $this->query()->insertOrIgnore([
                'id' => Data::id(), 'tenant' => $tenant, 'step' => 'purpose',
                'data' => $this->encode([]), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $this->query()->where('tenant', $tenant)->lockForUpdate()->firstOrFail();
    }

    public function published(string $column, string $value): ?object
    {
        return $this->installed() ? $this->query()->whereNotNull('published_at')->where($column, $value)->first() : null;
    }

    public function forTenant(string $tenant): ?Installation
    {
        $row = $this->published('tenant', $tenant);

        return $row === null ? null : new Installation($row, $this->decode($row));
    }

    public function byAlias(string $id, string $kind): ?Installation
    {
        if (!preg_match('/^setup-([0-9a-hjkmnp-tv-z]{26})-'.preg_quote($kind, '/').'$/D', $id, $matches)) {
            return null;
        }
        $row = $this->published('id', strtoupper($matches[1]));

        return $row === null ? null : new Installation($row, $this->decode($row));
    }

    public function installations(): iterable
    {
        return $this->installed()
            ? $this->query()->whereNotNull('published_at')->orderBy('id')->cursor()
            : [];
    }

    public function update(object $row, array $attributes): object
    {
        $this->query()->where('id', $row->id)->update($attributes + ['updated_at' => Data::now()]);

        return (object) array_replace((array) $row, $attributes);
    }

    public function locked(string $id): object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    public function decode(object $row): array
    {
        return Data::array(Crypt::decryptString($row->data));
    }

    public function encode(array $data): string
    {
        return Crypt::encryptString(Data::json($data));
    }

    private function query(): Builder
    {
        return DB::table('voice_agent_setups');
    }
}
