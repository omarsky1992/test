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
        'darbuna' => 'دربونة (ينسخ الإحداثيات ← «فتح» ← الصقها بالبحث)',
    ];

    /** Darbuna (iq.darbuna.app) has no published location link: it is opened on Android with the location as
     *  a map link, and when it does not take it, its store page (with «فتح») opens; the coordinates are copied
     *  first, to paste in its search. */
    public const DARBUNA_PACKAGE = 'iq.darbuna.app';

    /** Darbuna on the App Store (an iPhone cannot open the Android link). */
    public const DARBUNA_IOS = 'https://apps.apple.com/iq/app/id6823260015';

    /** @return array<string, string> app => url */
    public static function for(float|string $lat, float|string $lng): array
    {
        $ll = number_format((float) $lat, 7, '.', '').','.number_format((float) $lng, 7, '.', '');

        return [
            'choose' => "geo:{$ll}?q={$ll}",
            'google' => "https://www.google.com/maps/dir/?api=1&destination={$ll}",
            'waze' => "https://waze.com/ul?ll={$ll}&navigate=yes",
            'apple' => "https://maps.apple.com/?daddr={$ll}",
            'darbuna' => 'intent://www.google.com/maps/dir/?api=1&destination='.$ll.'#Intent;scheme=https;package='.self::DARBUNA_PACKAGE
                .';S.browser_fallback_url='.rawurlencode('https://play.google.com/store/apps/details?id='.self::DARBUNA_PACKAGE).';end',
        ];
    }

    /** «33.3128000,44.3615000»: what is copied or shared to paste in any map app. */
    public static function coordinates(float|string $lat, float|string $lng): string
    {
        return number_format((float) $lat, 7, '.', '').','.number_format((float) $lng, 7, '.', '');
    }

    /** JavaScript that copies the coordinates (before opening an app that may not take the location). */
    public static function copyJs(string $coordinates): string
    {
        return 'try{navigator.clipboard&&navigator.clipboard.writeText('.json_encode($coordinates).')}catch(e){}';
    }

    /**
     * Darbuna takes no location from a web page (no link, no geo:, not in the share sheet): the coordinates are
     * copied and the employee told to paste them in its search; Android opens it through its store page
     * («فتح»), an iPhone its App Store page.
     */
    public static function darbunaJs(string $coordinates): string
    {
        return self::copyJs($coordinates)
            .';alert('.json_encode("نُسخت الإحداثيات: {$coordinates}\nاضغط «فتح» بصفحة دربونة، والصقها بالبحث.").')'
            .';if(/iPhone|iPad|iPod/i.test(navigator.userAgent)){window.location.href='.json_encode(self::DARBUNA_IOS, JSON_UNESCAPED_SLASHES).';return false;}';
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
        return ! in_array($app, ['choose', 'darbuna'], true);
    }
}
