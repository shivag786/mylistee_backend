<?php

namespace App\Support;

/**
 * Mobile numbers with a country code.
 *
 * Indian numbers are kept as their 10 digits, as they always have been, so
 * every account made before this still matches. Any other country is kept as
 * "+<code><number>". Only the countries listed here are accepted, and only
 * digits of the right length -- anything else is turned away before it gets
 * near a query.
 */
final class Phone
{
    public const DEFAULT_COUNTRY = 'IN';

    /** ISO code => [dial code, name, shortest, longest] */
    public const COUNTRIES = [
        'IN' => ['91', 'India', 10, 10],
        'AE' => ['971', 'United Arab Emirates', 9, 9],
        'SA' => ['966', 'Saudi Arabia', 9, 9],
        'QA' => ['974', 'Qatar', 8, 8],
        'OM' => ['968', 'Oman', 8, 8],
        'KW' => ['965', 'Kuwait', 8, 8],
        'BH' => ['973', 'Bahrain', 8, 8],
        'NP' => ['977', 'Nepal', 10, 10],
        'BD' => ['880', 'Bangladesh', 10, 10],
        'LK' => ['94', 'Sri Lanka', 9, 9],
        'SG' => ['65', 'Singapore', 8, 8],
        'MY' => ['60', 'Malaysia', 9, 10],
        'AU' => ['61', 'Australia', 9, 9],
        'GB' => ['44', 'United Kingdom', 10, 10],
        'US' => ['1', 'USA / Canada', 10, 10],
    ];

    /**
     * The number as it is stored, or null when it is not a valid mobile for
     * that country.
     */
    public static function normalize(?string $country, ?string $number): ?string
    {
        $iso = strtoupper(trim((string) ($country ?: self::DEFAULT_COUNTRY)));
        $spec = self::COUNTRIES[$iso] ?? null;
        if ($spec === null) {
            return null;
        }
        [$dial, , $min, $max] = $spec;

        $digits = preg_replace('/\D+/', '', (string) $number) ?? '';
        // Someone typed the country code too, or a leading 0.
        if (strlen($digits) > $max && str_starts_with($digits, $dial) && strlen($digits) - strlen($dial) >= $min) {
            $digits = substr($digits, strlen($dial));
        }
        $digits = ltrim($digits, '0');
        if (strlen($digits) < $min || strlen($digits) > $max) {
            return null;
        }

        if ($iso === 'IN') {
            return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
        }

        return '+'.$dial.$digits;
    }

    /**
     * Every way an older account might have this number saved, for lookups.
     *
     * @return list<string>
     */
    public static function variants(string $stored): array
    {
        if (preg_match('/^[6-9]\d{9}$/', $stored) === 1) {
            return [$stored, "+91{$stored}", "91{$stored}", "0{$stored}"];
        }

        return [$stored];
    }

    /** Full international digits for WhatsApp, e.g. 971501234567; null when not a "+" number we accept. */
    public static function international(string $stored): ?string
    {
        if (! str_starts_with($stored, '+')) {
            return null;
        }
        $digits = substr($stored, 1);
        foreach (self::COUNTRIES as $iso => [$dial, , $min, $max]) {
            if ($iso !== 'IN' && str_starts_with($digits, $dial)) {
                $len = strlen($digits) - strlen($dial);
                if ($len >= $min && $len <= $max && ctype_digit($digits)) {
                    return $digits;
                }
            }
        }

        return null;
    }

    /** The validation rule for a country field. */
    public static function countryRule(): string
    {
        return 'in:'.implode(',', array_keys(self::COUNTRIES));
    }
}
