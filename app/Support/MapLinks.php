<?php

namespace App\Support;

/**
 * Directions to a point in the map app the employee chooses. «geo:» lets the phone offer every map app
 * it has (Waze, Darbuna, Google Maps…; Android asks once and can remember the choice); the others open
 * one app directly (Waze and Google Maps also work on a computer, Apple Maps on an iPhone).
 */
final class MapLinks
{
    public const APPS = [
        'choose' => '📱 اختيار التطبيق (وايز، دربونة…)',
        'google' => 'خرائط Google',
        'waze' => 'Waze',
        'apple' => 'خرائط Apple (آيفون)',
    ];

    /** @return array<string, string> app => url */
    public static function for(float|string $lat, float|string $lng): array
    {
        $ll = number_format((float) $lat, 7, '.', '').','.number_format((float) $lng, 7, '.', '');

        return [
            'choose' => "geo:{$ll}?q={$ll}",
            'google' => "https://www.google.com/maps/dir/?api=1&destination={$ll}",
            'waze' => "https://waze.com/ul?ll={$ll}&navigate=yes",
            'apple' => "https://maps.apple.com/?daddr={$ll}",
        ];
    }

    /** «33.31,44.36» (the GPS the company site gives an account) → [lat, lng], or null. */
    public static function parse(?string $text): ?array
    {
        return $text !== null && preg_match('/^\s*(-?\d{1,3}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', $text, $m)
            ? [(float) $m[1], (float) $m[2]] : null;
    }

    /** A «geo:» link is handed to the phone in the same tab; web links open in a new one. */
    public static function newTab(string $app): bool
    {
        return $app !== 'choose';
    }
}
