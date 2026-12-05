<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Credit sales (SUNAT requires "Crédito" with each installment and its due date on the factura) and
 * documents in US dollars (the exchange rate converts the S/ 700 thresholds and the detraction to soles).
 * All three are part of the signed document, so they are frozen after issue like the other fiscal data.
 */
return new class extends Migration
{
    private const FROZEN = [
        'company_id', 'customer_id', 'doc_type', 'series', 'number', 'issue_date', 'currency', 'operation_type',
        'subtotal', 'igv', 'total', 'hash_cpe', 'qr_payload', 'xml_path', 'related_invoice_id',
        'credit_note_reason_code', 'credit_note_reason_desc', 'detraction_code', 'detraction_percent',
        'detraction_amount', 'detraction_account', 'public_token', 'external_id', 'sunat_env',
    ];

    private const ADDED = ['payment_method', 'installments', 'exchange_rate'];

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('payment_method', 10)->default('contado')->after('currency');
            $table->json('installments')->nullable()->after('payment_method');
            $table->decimal('exchange_rate', 8, 3)->nullable()->after('installments');
        });

        if (DB::getDriverName() === 'pgsql') {
            $this->protect([...self::FROZEN, ...self::ADDED]);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->protect(self::FROZEN);
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(self::ADDED);
        });
    }

    /** Same function as 2026_12_05_000001, with the given frozen columns. */
    private function protect(array $columns): void
    {
        $changed = collect($columns)->map(fn (string $column) => "NEW.{$column}::text IS DISTINCT FROM OLD.{$column}::text")->implode(' OR ');

        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION protect_issued_invoice() RETURNS trigger AS \$\$
            BEGIN
                IF OLD.hash_cpe IS NULL THEN
                    RETURN COALESCE(NEW, OLD);
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Comprobante % %-% emitido: no se puede eliminar (use una nota de crédito).', OLD.doc_type, OLD.series, OLD.number;
                END IF;
                IF {$changed} THEN
                    RAISE EXCEPTION 'Comprobante % %-% emitido: sus datos fiscales no se pueden modificar.', OLD.doc_type, OLD.series, OLD.number;
                END IF;
                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;
        SQL);
    }
};
