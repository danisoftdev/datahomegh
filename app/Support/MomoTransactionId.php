<?php

namespace App\Support;

final class MomoTransactionId
{
    public static function normalize(mixed $raw): string
    {
        $id = strtoupper(trim((string) $raw));
        $id = preg_replace('/\s+/', '', $id) ?? '';

        return $id;
    }

    public static function isValid(string $normalized): bool
    {
        if ($normalized === '' || strlen($normalized) < 6 || strlen($normalized) > 64) {
            return false;
        }

        return (bool) preg_match('/^[A-Z0-9._-]+$/', $normalized);
    }
}