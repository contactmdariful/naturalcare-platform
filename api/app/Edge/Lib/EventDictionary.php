<?php

namespace App\Edge\Lib;

/** Port of _shared/event-dictionary.ts. */
class EventDictionary
{
    public const MAP = [
        'page_view' => ['meta' => 'PageView', 'tiktok' => 'Pageview', 'ga4' => 'page_view', 'monetary' => false, 'serverOnly' => false],
        'view_content' => ['meta' => 'ViewContent', 'tiktok' => 'ViewContent', 'ga4' => 'view_item', 'monetary' => true, 'serverOnly' => false],
        'add_to_cart' => ['meta' => 'AddToCart', 'tiktok' => 'AddToCart', 'ga4' => 'add_to_cart', 'monetary' => true, 'serverOnly' => false],
        'initiate_checkout' => ['meta' => 'InitiateCheckout', 'tiktok' => 'InitiateCheckout', 'ga4' => 'begin_checkout', 'monetary' => true, 'serverOnly' => false],
        'add_payment_info' => ['meta' => 'AddPaymentInfo', 'tiktok' => 'AddPaymentInfo', 'ga4' => 'add_payment_info', 'monetary' => true, 'serverOnly' => false],
        'lead' => ['meta' => 'Lead', 'tiktok' => 'SubmitForm', 'ga4' => 'generate_lead', 'monetary' => false, 'serverOnly' => false],
        'contact' => ['meta' => 'Contact', 'tiktok' => 'Contact', 'ga4' => 'contact', 'monetary' => false, 'serverOnly' => false],
        'purchase' => ['meta' => 'Purchase', 'tiktok' => 'CompletePayment', 'ga4' => 'purchase', 'monetary' => true, 'serverOnly' => true],
    ];

    /** @return array{key:string,def:array}|null */
    public static function resolve(string $name): ?array
    {
        $k = strtolower(trim($name));
        if (isset(self::MAP[$k])) {
            return ['key' => $k, 'def' => self::MAP[$k]];
        }
        foreach (self::MAP as $key => $def) {
            foreach ([$def['meta'], $def['tiktok'], $def['ga4']] as $n) {
                if ($n && strtolower($n) === $k) {
                    return ['key' => $key, 'def' => $def];
                }
            }
        }

        return null;
    }

    public static function buildEventId(string $key, string $dedupe): string
    {
        return $key.'_'.mb_substr((string) preg_replace('/[^A-Za-z0-9_:\-.]/', '', $dedupe), 0, 150);
    }
}
