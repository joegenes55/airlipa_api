<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class Reference
{
    /** Characters that cannot be confused when a reference is read aloud. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Build a short, non-sequential reference such as "PP-4F7K-2Q".
     */
    public static function make(string $prefix, int $groups = 1, int $length = 4): string
    {
        $parts = [];

        for ($group = 0; $group < $groups; $group++) {
            $part = '';
            for ($character = 0; $character < $length; $character++) {
                $part .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $parts[] = $part;
        }

        return strtoupper($prefix).'-'.implode('-', $parts);
    }

    /**
     * A reference that is not already present in the given table/column.
     */
    public static function unique(string $prefix, string $table, string $column = 'reference', int $groups = 1): string
    {
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $candidate = self::make($prefix, $groups);

            if (! DB::table($table)->where($column, $candidate)->exists()) {
                return $candidate;
            }
        }

        return strtoupper($prefix).'-'.strtoupper(Str::random(10));
    }
}
