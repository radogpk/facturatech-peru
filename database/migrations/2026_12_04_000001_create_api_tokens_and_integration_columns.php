<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 100);
            $table->string('token_hash', 64)->unique();
            $table->string('token_prefix', 12);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('external_id', 100)->nullable()->after('company_id');
            $table->string('channel', 10)->default('web')->after('external_id');
            $table->unique(['company_id', 'external_id']);
        });

        Schema::table('companies', function (Blueprint $table) {
            $table->string('webhook_url', 500)->nullable();
            $table->text('webhook_secret_enc')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['webhook_url', 'webhook_secret_enc']);
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'external_id']);
            $table->dropColumn(['external_id', 'channel']);
        });

        Schema::dropIfExists('api_tokens');
    }
};
