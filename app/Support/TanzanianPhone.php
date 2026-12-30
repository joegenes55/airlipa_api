<?php

namespace App\Support;

class TanzanianPhone
{
    /**
     * Normalize a Tanzanian mobile number to E.164 (+255XXXXXXXXX).
     *
     * Accepts 0713 004 551, 255713004551 and +255 713 004 551. Anything else is
     * returned unchanged so validation can reject it with a clear message.
     */
    public static function normalize(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value) ?? '';

        if (str_starts_with($digits, '255') && strlen($digits) === 12) {
            return '+'.$digits;
        }

        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '+255'.substr($digits, 1);
        }

        if (strlen($digits) === 9) {
            return '+255'.$digits;
        }

        return '+'.$digits;
    }

    /**
     * The local form customers recognize: 0713 004 551.
     */
    public static function local(string $e164): string
    {
        $digits = preg_replace('/\D/', '', $e164) ?? '';

        if (str_starts_with($digits, '255') && strlen($digits) === 12) {
            return '0'.substr($digits, 3);
        }

        return $digits;
    }
}
