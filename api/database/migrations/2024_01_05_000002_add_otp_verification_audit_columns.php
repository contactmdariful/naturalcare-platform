<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** customer-auth / create-order-secure write ip_address + user_agent on otp_verifications, but the Postgres table never had them,
 *  so the single-use OTP token was silently never issued. Additive nullable columns make the intended path work. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_verifications', function (Blueprint $t) {
            if (! Schema::hasColumn('otp_verifications', 'ip_address')) {
                $t->text('ip_address')->nullable();
            }
            if (! Schema::hasColumn('otp_verifications', 'user_agent')) {
                $t->text('user_agent')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('otp_verifications', function (Blueprint $t) {
            $t->dropColumn(['ip_address', 'user_agent']);
        });
    }
};
