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
        Schema::create('orders', function (Blueprint $table) {
            // status: allowed values (order_status enum) - pending, confirmed, shipped, delivered, cancelled, returned, abandoned, hold, processing, waiting, partial_delivered, spam
            // payment_status: allowed values (payment_status enum) - unpaid, partial, paid, refunded
            $table->uuid('id')->primary();
            $table->string('order_number', 50)->nullable();
            $table->uuid('customer_id')->nullable();
            $table->text('customer_name');
            $table->string('customer_phone', 20);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('status', 50)->default('pending');
            $table->timestamp('created_at', 6)->useCurrent();
            $table->timestamp('updated_at', 6)->useCurrent();
            $table->text('shipping_district')->nullable();
            $table->text('shipping_area')->nullable();
            $table->text('shipping_method')->nullable();
            $table->decimal('discount_amount', 12, 2)->nullable()->default(0);
            $table->text('discount_type')->nullable();
            $table->uuid('coupon_id')->nullable();
            $table->text('coupon_code')->nullable();
            $table->decimal('advance_payment', 12, 2)->nullable()->default(0);
            $table->decimal('paid_amount', 12, 2)->nullable()->default(0);
            $table->decimal('due_amount', 12, 2)->nullable()->default(0);
            $table->text('payment_method')->nullable()->default('cod');
            $table->string('payment_status', 50)->nullable()->default('unpaid');
            $table->longText('notes')->nullable();
            $table->longText('admin_notes')->nullable();
            $table->uuid('courier_id')->nullable();
            $table->text('courier_name')->nullable();
            $table->text('consignment_id')->nullable();
            $table->text('tracking_number')->nullable();
            $table->text('tracking_url')->nullable();
            $table->text('delivery_status')->nullable();
            $table->uuid('landing_page_id')->nullable();
            $table->text('source')->nullable();
            $table->text('utm_source')->nullable();
            $table->text('utm_medium')->nullable();
            $table->text('utm_campaign')->nullable();
            $table->text('ip_address')->nullable();
            $table->text('user_agent')->nullable();
            $table->string('device_id', 64)->nullable(); // verified against live data: max 36 chars
            $table->text('fbp')->nullable();
            $table->text('fbc')->nullable();
            $table->text('external_id')->nullable();
            $table->boolean('is_deleted')->nullable()->default(false);
            $table->timestamp('deleted_at', 6)->nullable();
            $table->timestamp('shipped_at', 6)->nullable();
            $table->timestamp('delivered_at', 6)->nullable();
            $table->timestamp('cancelled_at', 6)->nullable();
            $table->json('metadata')->nullable()->default('{}');
            $table->decimal('subtotal', 12, 2)->nullable()->default(0);
            $table->decimal('shipping_cost', 12, 2)->nullable()->default(0);
            $table->text('shipping_zone')->nullable();
            $table->text('customer_address')->nullable();
            $table->integer('risk_score')->nullable()->default(0);
            $table->boolean('is_flagged')->nullable()->default(false);
            $table->text('tracking_code')->nullable();
            $table->boolean('requires_advance_payment')->nullable()->default(false);
            $table->text('advance_payment_status')->nullable()->default('not_required');
            $table->decimal('advance_payment_amount', 12, 2)->nullable();
            $table->text('payment_transaction_id')->nullable();
            $table->text('discount_note')->nullable();
            $table->text('traffic_source')->nullable();
            $table->text('traffic_medium')->nullable();
            $table->text('campaign_name')->nullable();
            $table->text('order_source')->nullable();
            $table->text('risk_level')->nullable();
            $table->text('manual_review_status')->nullable();
            $table->decimal('customer_rating', 6, 2)->nullable();
            $table->longText('admin_review_notes')->nullable();
            $table->text('pathao_consignment_id')->nullable();
            $table->text('pathao_status')->nullable();
            $table->longText('last_error')->nullable();
            $table->text('purchase_event_status')->nullable();
            $table->text('order_type')->nullable();
            $table->text('facebook_event_id')->nullable();
            $table->decimal('sub_total', 20, 6)->nullable()->default(0);
            $table->decimal('shipping_charge', 20, 6)->nullable()->default(0);
            $table->text('browser_ip')->nullable();
            $table->text('attribution_source')->nullable()->default('direct');
            $table->text('fb_event_id')->nullable();
            $table->text('customer_email')->nullable();
            $table->json('attribution_data')->nullable()->default('{}');
            $table->text('purchase_event_id')->nullable();
            $table->text('source_type')->nullable();
            $table->text('source_platform')->nullable();
            $table->text('source_campaign')->nullable();
            $table->text('source_adset')->nullable();
            $table->text('source_ad')->nullable();
            $table->text('source_session_id')->nullable();
            $table->text('attribution_confidence')->nullable();
            $table->text('attribution_match_method')->nullable();
            $table->timestamp('purchase_event_sent_at', 6)->nullable();
            $table->text('purchase_event_error')->nullable();
            $table->text('tiktok_purchase_event_id')->nullable();
            $table->text('tiktok_purchase_status')->nullable();
            $table->timestamp('tiktok_purchase_sent_at', 6)->nullable();
            $table->text('tiktok_purchase_error')->nullable();
            $table->uuid('assigned_to')->nullable();
            $table->text('assigned_to_name')->nullable();
            $table->uuid('locked_by')->nullable();
            $table->text('locked_by_name')->nullable();
            $table->timestamp('locked_at', 6)->nullable();
            $table->text('legacy_order_number')->nullable();
            $table->text('status_reason')->nullable();
            $table->timestamp('follow_up_at', 6)->nullable();
            $table->text('hold_previous_status')->nullable();
            $table->text('cancel_source')->nullable();
            $table->boolean('cod_manual')->default(false);
            $table->decimal('cod_manual_amount', 20, 6)->nullable();
            $table->text('cod_manual_reason')->nullable();
            $table->integer('reship_count')->default(0);
            $table->json('previous_consignments')->default('[]');
            $table->integer('shipping_city_id')->nullable();
            $table->integer('shipping_zone_id')->nullable();
            $table->text('shipping_thana')->nullable();
            $table->timestamp('status_changed_at', 6)->nullable();
            $table->text('courier_provider')->nullable();
            $table->text('courier_status')->nullable();
            $table->text('courier_status_raw')->nullable();
            $table->timestamp('courier_last_webhook_at', 6)->nullable();
            $table->timestamp('courier_synced_at', 6)->nullable();
            $table->text('customer_gender')->nullable();
            $table->text('advance_payment_method')->nullable();
            $table->text('advance_payment_notes')->nullable();
            $table->timestamp('advance_payment_collected_at', 6)->nullable();
            $table->uuid('advance_payment_collected_by')->nullable();
            $table->timestamp('lock_started_at', 6)->nullable();
            $table->unique(['order_number']);
            $table->index(['device_id', 'created_at']);
            $table->index(['customer_phone', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
