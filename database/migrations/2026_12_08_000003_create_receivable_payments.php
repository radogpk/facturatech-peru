<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Collections of credit sales. The invoice itself never changes (it is a signed document):
        // payments live here and only the non-fiscal settled_at mark is set on the invoice.
        Schema::create('receivable_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->date('paid_at');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'paid_at']);
            $table->index('invoice_id');
            $table->index('recorded_by');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->timestamp('settled_at')->nullable();
        });

        // The "por cobrar" list reads only credit sales still open, however many documents a merchant has.
        DB::statement("CREATE INDEX invoices_open_credit_index ON invoices (company_id, sunat_env) WHERE payment_method = 'credito' AND settled_at IS NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS invoices_open_credit_index');
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('settled_at');
        });
        Schema::dropIfExists('receivable_payments');
    }
};
