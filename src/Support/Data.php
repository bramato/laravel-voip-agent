<?php

namespace Bramato\VoiceAgent\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class Data
{
    public static function id(): string
    {
        return (string) Str::ulid();
    }

    public static function now(): Carbon
    {
        return Carbon::now('UTC');
    }

    public static function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function array(?string $value): array
    {
        return $value === null ? [] : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function phone(?string $value): ?string
    {
        return $value !== null && preg_match('/^\+[1-9][0-9]{6,14}$/D', $value) ? $value : null;
    }

    public static function identifier(mixed $value, int $max = 191): ?string
    {
        return is_string($value) && strlen($value) <= $max && preg_match('/^[!-~]+$/D', $value)
            ? $value
            : null;
    }

    public static function attemptToken(?string $value): ?string
    {
        return $value !== null && preg_match('/^[a-f0-9]{48}$/D', $value) ? $value : null;
    }

    public static function key(string ...$parts): string
    {
        return hash('sha256', self::json($parts));
    }
}
