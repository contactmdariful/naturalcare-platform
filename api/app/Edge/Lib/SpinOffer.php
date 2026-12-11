<?php

namespace App\Edge\Lib;

use App\Edge\U;

/** Port of _shared/spinOffer.ts */
class SpinOffer
{
    public const SEGMENTS = [10, 20, 30, 40, 50, 60, 70, 80, 90, 100];

    public static function isOffer(mixed $v): bool
    {
        if (! is_array($v)) {
            return false;
        }
        $orig = U::num($v['original_price'] ?? null);
        $offer = U::num($v['offer_price'] ?? null);

        return is_string($v['id'] ?? null) && is_string($v['product_id'] ?? null)
            && $orig !== null && $orig > 0 && $offer !== null && $offer > 0 && $offer <= $orig
            && in_array($v['wheel_result'] ?? null, self::SEGMENTS, true);
    }
}
