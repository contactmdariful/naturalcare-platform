<?php

namespace App\Supa\Rpc;

use App\Supa\Ctx;
use Illuminate\Support\Facades\DB;

/** Public landing-page / storefront readers. */
class Landing extends Base
{
    private static function jv(?string $json, mixed $default = null): mixed
    {
        if ($json === null) {
            return $default;
        }

        return json_decode($json);
    }

    private static function bool(mixed $v): ?bool
    {
        return $v === null ? null : (bool) (int) $v;
    }

    private static function images(string $productId, bool $ordered): ?array
    {
        $q = DB::table('product_images')->where('product_id', $productId);
        if ($ordered) {
            $q->orderByRaw('sort_order IS NULL, sort_order');
        }
        $rows = $q->get(['url', 'alt_text', 'sort_order']);

        return $rows->isEmpty() ? null : array_map(fn ($i) => self::obj(['image_url' => $i->url, 'alt_text' => $i->alt_text,
            'sort_order' => $i->sort_order === null ? null : (int) $i->sort_order]), $rows->all());
    }

    private static function productHead(object $p): array
    {
        return ['id' => $p->id, 'name_en' => $p->name_en, 'slug' => $p->slug, 'description_en' => $p->description_en,
            'price' => N::json($p->price), 'compare_price' => N::json($p->compare_price), 'is_active' => self::bool($p->is_active),
            'is_landing_product' => self::bool($p->is_landing_product), 'free_shipping' => self::bool($p->free_shipping)];
    }

    private static function simpleVariants(string $productId): ?array
    {
        $rows = DB::table('product_variants')->where('product_id', $productId)->where('is_active', 1)->get(['id', 'name', 'price', 'compare_price', 'is_active']);

        return $rows->isEmpty() ? null : array_map(fn ($v) => self::obj(['id' => $v->id, 'name' => $v->name, 'price' => N::json($v->price),
            'compare_price' => N::json($v->compare_price), 'is_active' => self::bool($v->is_active)]), $rows->all());
    }

    public static function getLandingHomepageProduct(Ctx $ctx): ?object
    {
        $val = json_decode((string) DB::table('site_settings')->where('key', 'homepage_landing')->value('value'), true);
        $lpId = is_array($val) ? ($val['landing_page_id'] ?? null) : null;
        if ($lpId !== null && ! DB::table('landing_pages')->where('id', $lpId)->where('is_active', 1)->where('status', 'published')->exists()) {
            $lpId = null;
        }
        if ($lpId === null) {
            return null;
        }
        $row = DB::table('landing_pages as lp')->join('products as p', 'lp.product_id', '=', 'p.id')->where('lp.id', $lpId)
            ->first(['p.*', 'lp.id as lp_id', 'lp.slug as lp_slug', 'lp.template as lp_template', 'lp.title as lp_title', 'lp.theme_config as lp_theme']);
        if (! $row) {
            return null;
        }

        return self::obj(self::productHead($row) + [
            '__landing_page' => self::obj(['id' => $row->lp_id, 'slug' => $row->lp_slug, 'template' => $row->lp_template, 'title' => $row->lp_title,
                'theme_config' => self::jv($row->lp_theme, new \stdClass)]),
            'images' => self::images($row->id, false),
            'packaging_variants' => self::simpleVariants($row->id),
        ]);
    }

    public static function getLandingPageSections(Ctx $ctx, ?string $landingPageId): array
    {
        $rows = DB::table('landing_page_sections')->where('landing_page_id', $landingPageId)->where('is_active', 1)
            ->orderByRaw('sort_order IS NULL, sort_order')->get();

        return array_map(fn ($r) => Orders::rowJson('landing_page_sections', (array) $r), $rows->all());
    }

    public static function getLandingProductByLandingSlug(Ctx $ctx, ?string $slug): ?object
    {
        $row = DB::table('landing_pages as lp')->join('products as p', 'p.id', '=', 'lp.product_id')
            ->where('lp.slug', $slug)->where('lp.is_active', 1)->where('lp.status', 'published')->where('p.is_active', 1)
            ->first(['p.*', 'lp.id as lp_id', 'lp.slug as lp_slug', 'lp.template as lp_template', 'lp.title as lp_title', 'lp.meta_title as lp_meta_title',
                'lp.meta_description as lp_meta_description', 'lp.theme_config as lp_theme', 'lp.content as lp_content']);
        if (! $row) {
            return null;
        }
        $variants = DB::table('product_variants')->where('product_id', $row->id)->where('is_active', 1)
            ->orderByRaw('COALESCE(display_order, 0)')->get();

        return self::obj(self::productHead($row) + [
            '__landing_page' => self::obj(['id' => $row->lp_id, 'slug' => $row->lp_slug, 'template' => $row->lp_template, 'title' => $row->lp_title,
                'meta_title' => $row->lp_meta_title, 'meta_description' => $row->lp_meta_description,
                'theme_config' => self::jv($row->lp_theme, new \stdClass), 'content' => self::jv($row->lp_content, new \stdClass)]),
            'images' => self::images($row->id, true) ?? [],
            'packaging_variants' => array_map(fn ($pv) => self::obj([
                'id' => $pv->id, 'product_id' => $pv->product_id ?? $row->id, 'name' => $pv->name, 'label_en' => $pv->name, 'label_bn' => $pv->name,
                'slug' => null, 'sku' => $pv->sku, 'price' => N::json($pv->price), 'compare_price' => N::json($pv->compare_price),
                'free_shipping' => self::bool($row->free_shipping), 'is_recommended' => false, 'is_active' => self::bool($pv->is_active),
                'sort_order' => (int) ($pv->display_order ?? 0), 'stock_quantity' => $pv->stock_quantity === null ? null : (int) $pv->stock_quantity,
                'image_url' => $pv->image_url, 'capsule_count' => null, 'badge_text' => null,
            ]), $variants->all()),
        ]);
    }

    public static function getLandingProductBySlug(Ctx $ctx, ?string $slug): ?object
    {
        $p = DB::table('products')->where('slug', $slug)->where('is_active', 1)->where('is_landing_product', 1)->first();
        if (! $p) {
            return null;
        }

        return self::obj(self::productHead($p) + ['images' => self::images($p->id, false), 'packaging_variants' => self::simpleVariants($p->id)]);
    }

    public static function getLandingProductMetaById(Ctx $ctx, ?string $productId): ?object
    {
        $p = DB::table('products')->where('id', $productId)->first(['slug']);

        return $p ? self::obj(['slug' => $p->slug]) : null;
    }

    public static function getFileExtension(Ctx $ctx, ?string $name): ?string
    {
        if ($name === null || ! preg_match('/\.([^.]+)$/', $name, $m)) {
            return null;
        }

        return mb_strtolower($m[1]);
    }

    public static function getPublicTrackingConfig(Ctx $ctx): object
    {
        $get = function (string $key): ?array {
            $v = DB::table('site_settings')->where('key', $key)->first(['value']);
            if (! $v) {
                return null;
            }
            $d = json_decode((string) $v->value, true);

            return is_array($d) ? $d : [];
        };
        $t = fn (?array $s, string $k, string $d) => ($s !== null && array_key_exists($k, $s) && $s[$k] !== null) ? self::jtext($s, $k) : $d;
        $b = function (?array $s, string $k): bool {
            if ($s === null || ! array_key_exists($k, $s) || $s[$k] === null) {
                return false;
            }
            $v = strtolower(self::jtext($s, $k));
            if (in_array($v, ['t', 'true', 'y', 'yes', 'on', '1'], true)) {
                return true;
            }
            if (in_array($v, ['f', 'false', 'n', 'no', 'off', '0'], true)) {
                return false;
            }
            self::raise("invalid input syntax for type boolean: \"$v\"", '22P02');
        };
        $m = $get('meta_tracking_config');
        $g = $get('google_tracking_config');
        $tk = $get('tiktok_tracking_config');

        return self::obj([
            'meta' => $m === null ? null : self::obj(['pixel_id' => $t($m, 'pixel_id', ''), 'dataset_id' => $t($m, 'dataset_id', ''),
                'browser_pixel_enabled' => $b($m, 'browser_pixel_enabled'), 'server_capi_enabled' => $b($m, 'server_capi_enabled'),
                'purchase_on_confirm_enabled' => $b($m, 'purchase_on_confirm_enabled'), 'debug_enabled' => $b($m, 'debug_enabled'),
                'test_event_code' => $t($m, 'test_event_code', ''), 'site_url' => $t($m, 'site_url', '')]),
            'google' => $g === null ? null : self::obj(['gtm_container_id' => $t($g, 'gtm_container_id', ''), 'ga4_measurement_id' => $t($g, 'ga4_measurement_id', ''),
                'gtm_enabled' => $b($g, 'gtm_enabled'), 'ga4_gtag_enabled' => $b($g, 'ga4_gtag_enabled'), 'ga4_mp_enabled' => $b($g, 'ga4_mp_enabled'),
                'tracking_mode' => $t($g, 'tracking_mode', 'none'), 'debug_enabled' => $b($g, 'debug_enabled'), 'currency' => $t($g, 'currency', 'BDT')]),
            'tiktok' => $tk === null ? null : self::obj(['pixel_id' => $t($tk, 'pixel_id', ''), 'pixel_enabled' => $b($tk, 'pixel_enabled'),
                'events_api_enabled' => $b($tk, 'events_api_enabled'), 'test_event_code' => $t($tk, 'test_event_code', '')]),
        ]);
    }
}
