<?php

namespace App\Support\Mcp;

final class StaffMcpRevision
{
    /** @param array<string|int, mixed>|null $snapshot */
    public static function of(?array $snapshot): string
    {
        return hash_hmac('sha256', json_encode(self::canonical($snapshot), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), (string) config('app.key'));
    }

    public static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
