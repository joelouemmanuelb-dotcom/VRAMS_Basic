<?php

namespace App\Imports;

class MemberImportHeaders
{
    private const ALIASES = [
        'No.' => ['no', 'no / record number', 'record number'],
        'MemberID' => ['memberid', 'member id'],
        'Name' => ['name'],
        'Status' => ['status'],
        'Room No.' => ['room no'],
        'Remarks' => ['remarks'],
    ];

    public static function match(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = self::normalize($value);

        foreach (self::ALIASES as $header => $aliases) {
            if (in_array($normalized, $aliases, true)) {
                return $header;
            }
        }

        return null;
    }

    public static function matches(mixed $value, string $header): bool
    {
        return self::match($value) === $header;
    }

    private static function normalize(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return preg_replace('/\bno\.(?=\s|$)/u', 'no', $value) ?? $value;
    }
}
