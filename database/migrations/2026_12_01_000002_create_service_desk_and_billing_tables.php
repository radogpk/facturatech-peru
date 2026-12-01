<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('service_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->string('code', 20);
            $table->string('device_type', 60);
            $table->string('brand_model', 120);
            $table->string('serial_number', 80)->nullable();
            $table->text('problem_description');
            $table->text('diagnosis')->nullable();
            $table->string('status', 20)->default('received');
            $table->decimal('estimated_total', 12, 2)->default(0);
            $table->timestamp('received_at');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('service_order_id')->nullable()->constrained('service_orders')->nullOnDelete();
            $table->string('code', 20);
            $table->date('valid_until');
            $table->string('currency', 3)->default('PEN');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('igv', 12, 2);
            $table->decimal('total', 12, 2);
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('draft');
            $table->string('public_token', 64)->unique();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('unit_code', 5);
            $table->string('description');
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->string('igv_type', 2)->default('10');
            $table->decimal('line_total', 12, 2);
            $table->boolean('is_detraction_eligible')->default(false);
            $table->string('detraction_code', 4)->nullable();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('quotation_id')->nullable()->constrained('quotations')->nullOnDelete();
            $table->foreignId('service_order_id')->nullable()->constrained('service_orders')->nullOnDelete();
            $table->string('doc_type', 2);
            $table->string('series', 4);
            $table->unsignedInteger('number');
            $table->date('issue_date');
            $table->timestamp('issued_at');
            $table->timestamp('sunat_deadline_at');
            $table->string('currency', 3)->default('PEN');
            $table->string('operation_type', 4)->default('0101');
            $table->string('detraction_code', 4)->nullable();
            $table->decimal('detraction_percent', 5, 2)->nullable();
            $table->decimal('detraction_amount', 12, 2)->nullable();
            $table->string('detraction_account', 40)->nullable();
            $table->foreignId('related_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->string('credit_note_reason_code', 2)->nullable();
            $table->string('credit_note_reason_desc')->nullable();
            $table->decimal('subtotal', 12, 2);
            $table->decimal('igv', 12, 2);
            $table->decimal('total', 12, 2);
            $table->string('hash_cpe');
            $table->text('qr_payload');
            $table->string('xml_path');
            $table->string('cdr_path')->nullable();
            $table->string('sunat_status', 30)->index();
            $table->string('sunat_code', 10)->nullable();
            $table->text('sunat_message')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->string('public_token', 64)->unique();
            $table->timestamps();
            $table->unique(['company_id', 'series', 'number']);
        });

        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignId('item_id')->nullable()->constrained('items')->nullOnDelete();
            $table->string('unit_code', 5);
            $table->string('description');
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_value', 12, 4);
            $table->decimal('unit_price', 12, 2);
            $table->string('igv_type', 2);
            $table->decimal('igv_amount', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->boolean('is_detraction_eligible')->default(false);
            $table->string('detraction_code', 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_items');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
        Schema::dropIfExists('service_orders');
    }
};
