<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReviewPlacementsEmbedTest extends TestCase
{
    use DatabaseTransactions;

    public function test_aliased_embed_can_be_filtered_by_relation_name(): void
    {
        $lp = (string) Str::uuid();
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        DB::table('landing_pages')->insert(['id' => $lp, 'slug' => 'rv-'.substr($lp, 0, 6), 'title' => 'T']);
        DB::table('customer_reviews')->insert(['id' => $a, 'image_url' => 'https://x/a.webp', 'is_active' => 1]);
        DB::table('customer_reviews')->insert(['id' => $b, 'image_url' => 'https://x/b.webp', 'is_active' => 0]);
        foreach ([$a, $b] as $r) {
            DB::table('customer_review_placements')->insert(['id' => (string) Str::uuid(), 'review_id' => $r, 'landing_page_id' => $lp]);
        }
        $q = "/rest/v1/customer_review_placements?select=review:customer_reviews!inner(*)&landing_page_id=eq.$lp&customer_reviews.is_active=eq.true";
        $rows = $this->getJson($q, ['apikey' => 'x'])->assertOk()->json();
        $this->assertCount(1, $rows);
        $this->assertSame('https://x/a.webp', $rows[0]['review']['image_url']);
    }
}
