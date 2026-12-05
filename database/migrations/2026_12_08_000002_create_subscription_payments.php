<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // What the merchant pays the platform: last price and term, and the day the paid period ends.
            $table->date('paid_until')->nullable()->index();
            $table->decimal('plan_price', 10, 2)->nullable();
            $table->unsignedSmallInteger('billing_months')->nullable();
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->date('paid_at');
            $table->date('period_from');
            $table->date('period_to');
            $table->unsignedSmallInteger('months');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'period_to']);
            $table->index('paid_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_payments');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['paid_until', 'plan_price', 'billing_months']);
        });
    }
};
