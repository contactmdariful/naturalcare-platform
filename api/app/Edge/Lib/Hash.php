<?php

namespace App\Edge\Lib;

/** Port of _shared/hash.ts — identical normalisation + SHA-256 for every tracking provider. */
class Hash
{
    public static function sha256(string $s): string
    {
        return hash('sha256', $s);
    }

    public static function email(mixed $raw): string
    {
        return $raw ? mb_strtolower(trim((string) $raw)) : '';
    }

    public static function text(mixed $raw): string
    {
        return $raw ? mb_strtolower(trim((string) $raw)) : '';
    }

    /** Normalise to BD E.164 digits (8801XXXXXXXXX); other digit strings pass through; '' if no digits. */
    public static function phone(mixed $raw): string
    {
        if (! $raw) {
            return '';
        }
        $d = preg_replace('/\D/', '', (string) $raw);
        if ($d === '') {
            return '';
        }
        if (preg_match('/^8801[3-9]\d{8}$/', $d)) {
            return $d;
        }
        if (preg_match('/^01[3-9]\d{8}$/', $d)) {
            return '880'.$d;
        }
        if (preg_match('/^1[3-9]\d{8}$/', $d) && strlen($d) === 10) {
            return '880'.$d;
        }

        return $d;
    }

    public static function externalId(mixed $raw): string
    {
        return $raw ? trim((string) $raw) : '';
    }
}
