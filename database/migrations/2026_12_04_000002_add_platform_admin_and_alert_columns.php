<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_platform_admin')->default(false)->after('role');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('suspended_reason', 255)->nullable()->after('is_active');
            $table->timestamp('suspended_at')->nullable()->after('suspended_reason');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('deadline_alerted_at')->nullable()->after('sunat_deadline_at');
            $table->index(['sunat_status', 'sunat_deadline_at']);
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['sunat_status', 'sunat_deadline_at']);
            $table->dropColumn('deadline_alerted_at');
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['suspended_reason', 'suspended_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_platform_admin');
        });
    }
};
