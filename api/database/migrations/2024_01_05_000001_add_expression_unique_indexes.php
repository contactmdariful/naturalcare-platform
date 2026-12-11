<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Postgres enforced two rules with expression / partial unique indexes that a plain MySQL
 * index cannot express. They are recreated here with VIRTUAL generated columns (invisible to the
 * REST layer, which only knows the columns listed in database/supabase/schema.json):
 *
 *  - orders_idempotency_key_uniq: one order per metadata->>'idempotency_key'
 *      (create-order-secure relies on the 23505 error to de-duplicate double submits)
 *  - video_funnel_reactions_one_like: one 'like' per (funnel_id, device_id)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'idempotency_key_ix')) {
            DB::statement("ALTER TABLE orders ADD COLUMN idempotency_key_ix VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin AS (JSON_VALUE(metadata, '\$.idempotency_key')) VIRTUAL");
        }
        if (! $this->hasIndex('orders', 'orders_idempotency_key_uniq')) {
            DB::statement('ALTER TABLE orders ADD UNIQUE INDEX orders_idempotency_key_uniq (idempotency_key_ix)');
        }
        if (! Schema::hasColumn('video_funnel_reactions', 'like_device_ix')) {
            DB::statement("ALTER TABLE video_funnel_reactions ADD COLUMN like_device_ix VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin AS (IF(kind = 'like', device_id, NULL)) VIRTUAL");
        }
        if (! $this->hasIndex('video_funnel_reactions', 'video_funnel_reactions_one_like')) {
            DB::statement('ALTER TABLE video_funnel_reactions ADD UNIQUE INDEX video_funnel_reactions_one_like (funnel_id, like_device_ix)');
        }
    }

    private function hasIndex(string $table, string $name): bool
    {
        return DB::table('information_schema.statistics')->where('table_schema', DB::raw('DATABASE()'))->where('table_name', $table)->where('index_name', $name)->exists();
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE orders DROP INDEX IF EXISTS orders_idempotency_key_uniq');
        DB::statement('ALTER TABLE orders DROP COLUMN IF EXISTS idempotency_key_ix');
        DB::statement('ALTER TABLE video_funnel_reactions DROP INDEX IF EXISTS video_funnel_reactions_one_like');
        DB::statement('ALTER TABLE video_funnel_reactions DROP COLUMN IF EXISTS like_device_ix');
    }
};
