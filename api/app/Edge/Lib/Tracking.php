<?php

namespace App\Edge\Lib;

/** Port of the pieces of _shared/tracking-payload.ts that functions use. */
class Tracking
{
    public const MONETARY = ['Purchase', 'PlaceAnOrder', 'OrderConfirmed', 'OrderShipping', 'CompleteDelivery', 'CancelOrder', 'ReturnOrder', 'CompletePayment', 'purchase', 'purchase_delivered'];
    public const VALUE_RECOMMENDED = ['ViewContent', 'AddToCart', 'InitiateCheckout', 'AddPaymentInfo', 'Lead', 'Search', 'Subscribe', 'StartTrial', 'CompleteRegistration', 'AddToWishlist'];

    /** Finite, non-negative number or null (strips ৳ $ € £ ₹ , and whitespace from strings). */
    public static function safeNumericValue(mixed $raw): int|float|null
    {
        if ($raw === null) {
            return null;
        }
        if (is_int($raw) || is_float($raw)) {
            return is_finite((float) $raw) && $raw >= 0 ? $raw : null;
        }
        if (! is_string($raw)) {
            return null;
        }
        $c = trim(preg_replace('/[৳$€£₹,\s]/u', '', $raw));
        if ($c === '') {
            return null;
        }
        if (! is_numeric($c)) {
            return null;
        }
        $n = $c + 0;

        return is_finite((float) $n) && $n >= 0 ? $n : null;
    }

    public static function isMonetary(string $name): bool
    {
        return in_array($name, self::MONETARY, true);
    }

    /**
     * Normalise custom_data.value for Meta CAPI (mutates $cd).
     *
     * @return string ok | stripped | invalid_required | missing_required | not_required
     */
    public static function normalizeMetaValue(array &$cd, string $event): string
    {
        $raw = $cd['value'] ?? null;
        $v = self::safeNumericValue($raw);
        if (self::isMonetary($event)) {
            if ($v === null || $v < 0) {
                return $raw === null ? 'missing_required' : 'invalid_required';
            }
            $cd['value'] = $v;
            if (empty($cd['currency'])) {
                $cd['currency'] = 'BDT';
            }

            return 'ok';
        }
        if (in_array($event, self::VALUE_RECOMMENDED, true)) {
            if ($v === null || $v <= 0) {
                unset($cd['value'], $cd['currency']);

                return 'stripped';
            }
            $cd['value'] = $v;
            if (empty($cd['currency'])) {
                $cd['currency'] = 'BDT';
            }

            return 'ok';
        }
        unset($cd['value']);

        return 'not_required';
    }
}
