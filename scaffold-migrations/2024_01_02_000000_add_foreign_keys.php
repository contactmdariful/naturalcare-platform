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
        Schema::table('categories', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('categories')->nullOnDelete();
        });

        Schema::table('courier_logs', function (Blueprint $table) {
            $table->foreign('courier_id')->references('id')->on('couriers')->restrictOnDelete();
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
        });

        Schema::table('customer_review_placements', function (Blueprint $table) {
            $table->foreign('landing_page_id')->references('id')->on('landing_pages')->cascadeOnDelete();
            $table->foreign('review_id')->references('id')->on('customer_reviews')->cascadeOnDelete();
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreign('category_id')->references('id')->on('expense_categories')->restrictOnDelete();
        });

        Schema::table('incomes', function (Blueprint $table) {
            $table->foreign('category_id')->references('id')->on('income_categories')->restrictOnDelete();
        });

        Schema::table('incomplete_checkout_audit', function (Blueprint $table) {
            $table->foreign('checkout_id')->references('id')->on('abandoned_checkouts')->cascadeOnDelete();
        });

        Schema::table('landing_page_sections', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
        });

        Schema::table('meta_status_events', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('order_access_tokens', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('order_audit_history', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
        });

        Schema::table('order_notes', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreign('customer_id')->references('id')->on('customers')->restrictOnDelete();
        });

        Schema::table('pathao_areas', function (Blueprint $table) {
            $table->foreign('zone_id')->references('zone_id')->on('pathao_zones')->cascadeOnDelete();
        });

        Schema::table('pathao_shipments', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('pathao_zones', function (Blueprint $table) {
            $table->foreign('city_id')->references('city_id')->on('pathao_cities')->cascadeOnDelete();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->foreign('category_id')->references('id')->on('categories')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::table('product_reviews', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::table('product_specifications', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreign('color_id')->references('id')->on('colors')->restrictOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
        });

        Schema::table('role_permissions', function (Blueprint $table) {
            $table->foreign('permission_key')->references('key')->on('permissions')->cascadeOnDelete();
        });

        Schema::table('sms_dedupe', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('sms_logs', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
        });

        Schema::table('spin_funnel_results', function (Blueprint $table) {
            $table->foreign('funnel_id')->references('id')->on('spin_funnels')->restrictOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
        });

        Schema::table('spin_funnels', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
        });

        Schema::table('tiktok_status_events', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        Schema::table('tracking_alerts', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
        });

        Schema::table('tracking_event_logs', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->nullOnDelete();
        });

        Schema::table('tracking_sessions', function (Blueprint $table) {
            $table->foreign('visitor_id')->references('visitor_id')->on('tracking_visitors')->cascadeOnDelete();
        });

        Schema::table('tracking_touchpoints', function (Blueprint $table) {
            $table->foreign('session_id')->references('session_id')->on('tracking_sessions')->cascadeOnDelete();
            $table->foreign('visitor_id')->references('visitor_id')->on('tracking_visitors')->cascadeOnDelete();
        });

        Schema::table('user_permissions', function (Blueprint $table) {
            $table->foreign('permission_key')->references('key')->on('permissions')->cascadeOnDelete();
        });

        Schema::table('video_funnel_comments', function (Blueprint $table) {
            $table->foreign('funnel_id')->references('id')->on('video_funnels')->cascadeOnDelete();
        });

        Schema::table('video_funnel_reactions', function (Blueprint $table) {
            $table->foreign('funnel_id')->references('id')->on('video_funnels')->cascadeOnDelete();
        });

        Schema::table('video_funnels', function (Blueprint $table) {
            $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
        });

        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropForeign(['parent_id']);
        });

        Schema::table('courier_logs', function (Blueprint $table) {
            $table->dropForeign(['courier_id']);
            $table->dropForeign(['order_id']);
        });

        Schema::table('customer_review_placements', function (Blueprint $table) {
            $table->dropForeign(['landing_page_id']);
            $table->dropForeign(['review_id']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['category_id']);
        });

        Schema::table('incomes', function (Blueprint $table) {
            $table->dropForeign(['category_id']);
        });

        Schema::table('incomplete_checkout_audit', function (Blueprint $table) {
            $table->dropForeign(['checkout_id']);
        });

        Schema::table('landing_page_sections', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('landing_pages', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('meta_status_events', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('order_access_tokens', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('order_audit_history', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
            $table->dropForeign(['product_id']);
        });

        Schema::table('order_notes', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropForeign(['customer_id']);
        });

        Schema::table('pathao_areas', function (Blueprint $table) {
            $table->dropForeign(['zone_id']);
        });

        Schema::table('pathao_shipments', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('pathao_zones', function (Blueprint $table) {
            $table->dropForeign(['city_id']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropForeign(['category_id']);
            $table->dropForeign(['product_id']);
        });

        Schema::table('product_images', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('product_reviews', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('product_specifications', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropForeign(['color_id']);
            $table->dropForeign(['product_id']);
        });

        Schema::table('role_permissions', function (Blueprint $table) {
            $table->dropForeign(['permission_key']);
        });

        Schema::table('sms_dedupe', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('sms_logs', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('spin_funnel_results', function (Blueprint $table) {
            $table->dropForeign(['funnel_id']);
            $table->dropForeign(['product_id']);
        });

        Schema::table('spin_funnels', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('tiktok_status_events', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('tracking_alerts', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('tracking_event_logs', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });

        Schema::table('tracking_sessions', function (Blueprint $table) {
            $table->dropForeign(['visitor_id']);
        });

        Schema::table('tracking_touchpoints', function (Blueprint $table) {
            $table->dropForeign(['session_id']);
            $table->dropForeign(['visitor_id']);
        });

        Schema::table('user_permissions', function (Blueprint $table) {
            $table->dropForeign(['permission_key']);
        });

        Schema::table('video_funnel_comments', function (Blueprint $table) {
            $table->dropForeign(['funnel_id']);
        });

        Schema::table('video_funnel_reactions', function (Blueprint $table) {
            $table->dropForeign(['funnel_id']);
        });

        Schema::table('video_funnels', function (Blueprint $table) {
            $table->dropForeign(['product_id']);
        });

        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->dropForeign(['order_id']);
        });
    }
};
