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
        Schema::create('expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('category_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->longText('description')->nullable();
            $table->date('expense_date')->nullable()->useCurrent();
            $table->uuid('created_by')->nullable();
            $table->timestamp('created_at', 6)->nullable()->useCurrent();
            $table->text('reference')->nullable();
            $table->text('payment_method')->nullable();
            $table->boolean('is_paid')->nullable()->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
