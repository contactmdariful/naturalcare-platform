<?php

namespace App\Edge\Fns;

use App\Edge\EdgeFn;
use App\Edge\Out;
use App\Edge\Req;
use App\Edge\Sb;
use Illuminate\Http\Response;

/** Port of generate-sitemap: public XML sitemap of products, categories and static pages. */
class GenerateSitemap extends EdgeFn
{
    private const SITE = 'https://naturalcareltd.com';

    private static function lastmod(?string $v, string $now): string
    {
        return $v ? explode('T', $v)[0] : $now;
    }

    public function handle(Req $req): Response
    {
        if ($p = $this->preflight($req)) {
            return $p;
        }
        try {
            $sb = Sb::admin();
            $products = $sb->from('products')->select('slug, updated_at')->eq('is_active', true)->get()->data ?? [];
            $categories = $sb->from('categories')->select('slug, updated_at')->eq('is_active', true)->get()->data ?? [];
            $pages = $sb->from('static_pages')->select('slug, updated_at')->eq('is_published', true)->get()->data ?? [];
            $now = gmdate('Y-m-d');
            $s = self::SITE;
            $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n  <url>\n    <loc>{$s}/</loc>\n    <lastmod>{$now}</lastmod>\n    <changefreq>daily</changefreq>\n    <priority>1.0</priority>\n  </url>\n  <url>\n    <loc>{$s}/shop</loc>\n    <lastmod>{$now}</lastmod>\n    <changefreq>daily</changefreq>\n    <priority>0.9</priority>\n  </url>";
            $add = function (string $loc, ?string $u, string $freq, string $prio) use (&$xml, $now) {
                $lm = self::lastmod($u, $now);
                $xml .= "\n  <url>\n    <loc>{$loc}</loc>\n    <lastmod>{$lm}</lastmod>\n    <changefreq>{$freq}</changefreq>\n    <priority>{$prio}</priority>\n  </url>";
            };
            foreach ($products as $p) {
                $add("{$s}/product/{$p['slug']}", $p['updated_at'] ?? null, 'weekly', '0.8');
            }
            foreach ($categories as $c) {
                $add("{$s}/shop?category={$c['slug']}", $c['updated_at'] ?? null, 'weekly', '0.7');
            }
            foreach ($pages as $pg) {
                $add("{$s}/page/{$pg['slug']}", $pg['updated_at'] ?? null, 'monthly', '0.5');
            }
            $xml .= "\n</urlset>";

            return new Response($xml, 200, Out::$cors + ['Content-Type' => 'application/xml', 'Cache-Control' => 'public, max-age=3600']);
        } catch (\Throwable $e) {
            error_log('Sitemap generation error: '.$e->getMessage());

            return new Response('Error generating sitemap', 500, Out::$cors);
        }
    }
}
