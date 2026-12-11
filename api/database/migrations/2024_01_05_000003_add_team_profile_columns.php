<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The team UI and the manage-team function read/write display_name, address, designation, emergency_contact and notes on team_profiles,
 *  but the Postgres table only had full_name/phone/avatar_url, so those edits never persisted. Additive nullable columns. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('team_profiles', function (Blueprint $t) {
            foreach (['display_name', 'address', 'designation', 'emergency_contact', 'notes'] as $c) {
                if (! Schema::hasColumn('team_profiles', $c)) {
                    $t->text($c)->nullable();
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('team_profiles', function (Blueprint $t) {
            $t->dropColumn(['display_name', 'address', 'designation', 'emergency_contact', 'notes']);
        });
    }
};
