<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * public.order_number_seq — drives next_order_number() / orders.order_number.
 * MariaDB has native sequences (same NEXTVAL semantics: concurrency-safe,
 * never reused). The importer copies Supabase's current value with SETVAL.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE IF NOT EXISTS order_number_seq START WITH 1 INCREMENT BY 1 MINVALUE 1 NOCACHE');
    }

    public function down(): void
    {
        DB::statement('DROP SEQUENCE IF EXISTS order_number_seq');
    }
};
