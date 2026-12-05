<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_items', function (Blueprint $table) {
            // On a credit note line: the line of the original document it returns.
            $table->foreignId('source_item_id')->nullable()->constrained('invoice_items')->nullOnDelete();
        });

        Schema::table('companies', function (Blueprint $table) {
            // Facturas + boletas allowed per calendar month by the company's plan; null = unlimited.
            $table->unsignedInteger('monthly_quota')->nullable()->after('suspended_at');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('monthly_quota');
        });

        Schema::table('invoice_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_item_id');
        });
    }
};
