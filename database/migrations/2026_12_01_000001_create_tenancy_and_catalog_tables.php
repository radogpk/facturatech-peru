<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table) {
            $table->id();
            $table->string('ruc', 11)->unique();
            $table->string('razon_social');
            $table->string('nombre_comercial')->nullable();
            $table->string('direccion');
            $table->string('ubigeo', 6)->default('150101');
            $table->string('logo_path')->nullable();
            $table->string('cta_detraccion', 40)->nullable();
            $table->string('sunat_sol_user', 50)->nullable();
            $table->text('sunat_sol_pass_enc')->nullable();
            $table->string('cdt_pem_path')->nullable();
            $table->timestamp('cdt_expires_at')->nullable();
            $table->string('sunat_env', 10)->default('beta');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('id')->constrained('companies')->cascadeOnDelete();
            $table->string('role', 20)->default('admin')->after('password');
        });

        Schema::create('series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('doc_type', 2);
            $table->string('prefix', 4);
            $table->unsignedInteger('current_number')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'prefix']);
        });

        Schema::create('ruc_dni_cache', function (Blueprint $table) {
            $table->id();
            $table->string('doc_type', 1);
            $table->string('doc_number', 15);
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('ubigeo', 6)->nullable();
            $table->string('condition', 30)->nullable();
            $table->string('status', 30)->nullable();
            $table->timestamp('fetched_at');
            $table->unique(['doc_type', 'doc_number']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('doc_type', 1);
            $table->string('doc_number', 15);
            $table->string('name');
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'doc_type', 'doc_number']);
        });

        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('type', 10);
            $table->string('code', 40);
            $table->string('name');
            $table->string('unit_code', 5)->default('NIU');
            $table->decimal('price_pen', 12, 2);
            $table->string('igv_type', 2)->default('10');
            $table->boolean('is_detraction_eligible')->default(false);
            $table->string('detraction_code', 4)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('ruc_dni_cache');
        Schema::dropIfExists('series');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn('role');
        });
        Schema::dropIfExists('companies');
    }
};
