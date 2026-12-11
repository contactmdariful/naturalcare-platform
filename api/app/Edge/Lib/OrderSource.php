<?php

namespace App\Edge\Lib;

/** Port of _shared/orderSource.ts (traffic classification). */
class OrderSource
{
    public static function strengthFor(string $s): string
    {
        return match ($s) {
            'matched_by_phone_call', 'matched_by_checkout' => 'strong',
            'matched_by_phone' => 'medium',
            'admin_selected_call_match' => 'admin_selected',
            'mapped_by_landing_page_weak' => 'weak',
            default => 'none',
        };
    }

    public static function device(?string $ua): ?string
    {
        if (! $ua) {
            return null;
        }
        $s = strtolower($ua);
        if (preg_match('/ipad|tablet/', $s)) {
            return 'tablet';
        }
        if (preg_match('/mobile|iphone|android|silk|opera mini|blackberry/', $s)) {
            return 'mobile';
        }

        return 'desktop';
    }

    /** @return array{traffic_source:string,traffic_medium:string,device_type:?string} */
    public static function classify(array $i): array
    {
        $src = strtolower((string) ($i['utm_source'] ?? ''));
        $med = strtolower((string) ($i['utm_medium'] ?? ''));
        $ref = (string) ($i['referrer'] ?? '');
        $dev = self::device($i['user_agent'] ?? null);
        $isFb = ! empty($i['fbclid']) || ! empty($i['fbc']) || str_contains($src, 'facebook') || $src === 'fb' || $src === 'instagram' || $src === 'ig'
            || (bool) preg_match('/facebook\.com|fb\.com|fb\.me|m\.facebook|l\.facebook|instagram\.com/i', $ref);
        if ($isFb) {
            return ['traffic_source' => 'facebook', 'traffic_medium' => ($dev === 'mobile' || $dev === 'tablet') ? 'facebook_mobile' : 'facebook_desktop', 'device_type' => $dev];
        }
        if ($src === 'google' || preg_match('/google\.[a-z.]+/i', $ref)) {
            return ['traffic_source' => 'google', 'traffic_medium' => ($med === 'cpc' || $med === 'ppc') ? 'cpc' : 'organic', 'device_type' => $dev];
        }
        if ($src === 'tiktok' || preg_match('/tiktok\.com/i', $ref)) {
            return ['traffic_source' => 'tiktok', 'traffic_medium' => 'paid_social', 'device_type' => $dev];
        }
        if ($src !== '' || $med !== '') {
            $m = $med === 'cpc' ? 'cpc' : ($med === 'paid_social' ? 'paid_social' : ($med === 'referral' ? 'referral' : 'organic'));

            return ['traffic_source' => 'referral', 'traffic_medium' => $m, 'device_type' => $dev];
        }
        if ($ref !== '') {
            return ['traffic_source' => 'referral', 'traffic_medium' => 'referral', 'device_type' => $dev];
        }

        return ['traffic_source' => 'direct', 'traffic_medium' => 'organic', 'device_type' => $dev];
    }

    public static function build(string $orderSource, string $attributionSource, array $i): array
    {
        $t = self::classify($i);
        $n = fn (string $k) => ($i[$k] ?? null) ?: null;

        return ['order_source' => $orderSource, 'traffic_source' => $t['traffic_source'], 'traffic_medium' => $t['traffic_medium'], 'device_type' => $t['device_type'],
            'campaign_name' => $n('campaign_name') ?? $n('utm_campaign'), 'adset_name' => $n('adset_name') ?? $n('utm_content'), 'ad_name' => $n('ad_name') ?? $n('utm_term'),
            'campaign_id' => $n('campaign_id'), 'adset_id' => $n('adset_id'), 'ad_id' => $n('ad_id'), 'landing_page_slug' => $n('landing_page_slug'), 'product_slug' => $n('product_slug'),
            'attribution_source' => $attributionSource, 'attribution_strength' => self::strengthFor($attributionSource), 'fbclid' => $n('fbclid'), 'fbp' => $n('fbp'), 'fbc' => $n('fbc'),
            'original_ip' => $n('ip_address'), 'original_user_agent' => $n('user_agent')];
    }
}
