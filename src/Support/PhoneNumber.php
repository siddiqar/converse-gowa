<?php

declare(strict_types=1);

namespace Siddiqar\ConverseGowa\Support;

final class PhoneNumber
{
    /**
     * Normalize a WhatsApp phone or JID to the digits GOWA expects.
     *
     * Indonesian local numbers written as 08... become 628...; full
     * international numbers are kept as their digits.
     */
    public static function normalize(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (str_contains($value, '@')) {
            $value = explode('@', $value, 2)[0];
        }

        if (str_contains($value, ':')) {
            $value = explode(':', $value, 2)[0];
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if ($digits === '') {
            return null;
        }

        if (str_starts_with($digits, '0')) {
            return '62'.substr($digits, 1);
        }

        return $digits;
    }

    /**
     * Keep an explicit JID or normalize a phone number into a GOWA recipient.
     */
    public static function recipient(string $value): string
    {
        $value = trim($value);

        if (str_contains($value, '@')) {
            return $value;
        }

        return self::normalize($value) ?? $value;
    }
}
