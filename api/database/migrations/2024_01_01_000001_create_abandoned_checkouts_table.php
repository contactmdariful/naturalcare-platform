<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('abandoned_checkouts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('visitor_id')->nullable();
            $table->json('cart_data')->nullable();
            $table->json('customer_info')->nullable();
            $table->string('status', 20)->nullable()->default('draft');
            $table->boolean('is_deleted')->nullable()->default(false);
            $table->dateTime('recovered_at', 6)->nullable();
            $table->integer('call_attempt_count')->nullable()->default(0);
            $table->longText('recovery_notes')->nullable();
            $table->uuid('admin_user_id')->nullable();
            $table->json('items_json')->nullable();
            $table->decimal('subtotal', 10, 2)->nullable();
            $table->decimal('shipping_cost', 10, 2)->nullable();
            $table->decimal('total', 10, 2)->nullable();
            $table->text('customer_name')->nullable();
            $table->text('customer_phone')->nullable();
            $table->json('cart_json')->nullable();
            $table->text('recovery_status')->nullable()->default('pending');
            $table->text('session_id')->nullable();
            $table->string('phone', 20)->nullable();
            $table->text('name')->nullable();
            $table->text('address')->nullable();
            $table->text('district')->nullable();
            $table->text('city')->nullable();
            $table->uuid('product_id')->nullable();
            $table->integer('quantity')->default(1);
            $table->uuid('landing_page_id')->nullable();
            $table->text('landing_page_slug')->nullable();
            $table->json('partial_payload')->default('{}');
            $table->integer('completion_percent')->default(0);
            $table->text('admin_status')->default('new');
            $table->longText('admin_notes')->nullable();
            $table->uuid('converted_order_id')->nullable();
            $table->dateTime('last_activity_at', 6)->useCurrent();
            $table->dateTime('abandoned_at', 6)->nullable();
            $table->dateTime('lead_called_at', 6)->nullable();
            $table->dateTime('contacted_at', 6)->nullable();
            $table->uuid('contacted_by')->nullable();
            $table->text('priority')->default('warm');
            $table->json('attribution')->default('{}');
            $table->text('device_id')->nullable();
            $table->text('user_agent')->nullable();
            $table->text('ip_address')->nullable();
            $table->dateTime('deleted_at', 6)->nullable();
            $table->uuid('deleted_by')->nullable();
            $table->dateTime('archived_at', 6)->nullable();
            $table->uuid('locked_by')->nullable();
            $table->text('locked_by_name')->nullable();
            $table->dateTime('locked_at', 6)->nullable();
            $table->dateTime('lock_started_at', 6)->nullable();
            $table->uuid('assigned_to')->nullable();
            $table->text('assigned_to_name')->nullable();
            $table->dateTime('hold_until', 6)->nullable();
            $table->text('hold_reason')->nullable();
            $table->text('hold_by_name')->nullable();
            $table->text('thana')->nullable();
            $table->decimal('unit_price', 20, 6)->nullable();
            $table->decimal('discount_amount', 20, 6)->default(0);
            $table->text('discount_reason')->nullable();
            $table->longText('customer_note')->nullable();
            $table->dateTime('follow_up_at', 6)->nullable();
            $table->date('requested_delivery_date')->nullable();
            $table->dateTime('created_at', 6)->nullable();
            $table->dateTime('updated_at', 6)->nullable();
            $table->index(['phone', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('abandoned_checkouts');
    }
};
