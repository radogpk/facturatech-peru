<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Issued electronic documents are legal records (kept at least 5 years): once signed they cannot be
 * edited or deleted, and deleting a company must not take its documents with it.
 * Only the SUNAT tracking columns (status, codes, CDR, retries, alerts) may change after issue.
 */
return new class extends Migration
{
    /** Columns frozen once the document has a signature hash. */
    private const FROZEN = [
        'company_id', 'customer_id', 'doc_type', 'series', 'number', 'issue_date', 'currency', 'operation_type',
        'subtotal', 'igv', 'total', 'hash_cpe', 'qr_payload', 'xml_path', 'related_invoice_id',
        'credit_note_reason_code', 'credit_note_reason_desc', 'detraction_code', 'detraction_percent',
        'detraction_amount', 'detraction_account', 'public_token', 'external_id',
    ];

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
            $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $changed = collect(self::FROZEN)->map(fn (string $column) => "NEW.{$column} IS DISTINCT FROM OLD.{$column}")->implode(' OR ');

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

            CREATE TRIGGER invoices_protect_issued
                BEFORE UPDATE OR DELETE ON invoices
                FOR EACH ROW EXECUTE FUNCTION protect_issued_invoice();

            CREATE OR REPLACE FUNCTION protect_issued_invoice_item() RETURNS trigger AS \$\$
            BEGIN
                IF EXISTS (SELECT 1 FROM invoices WHERE id = OLD.invoice_id AND hash_cpe IS NOT NULL) THEN
                    RAISE EXCEPTION 'Las líneas de un comprobante emitido no se pueden modificar ni eliminar.';
                END IF;
                RETURN COALESCE(NEW, OLD);
            END;
            \$\$ LANGUAGE plpgsql;

            CREATE TRIGGER invoice_items_protect_issued
                BEFORE UPDATE OR DELETE ON invoice_items
                FOR EACH ROW EXECUTE FUNCTION protect_issued_invoice_item();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                DROP TRIGGER IF EXISTS invoice_items_protect_issued ON invoice_items;
                DROP TRIGGER IF EXISTS invoices_protect_issued ON invoices;
                DROP FUNCTION IF EXISTS protect_issued_invoice_item();
                DROP FUNCTION IF EXISTS protect_issued_invoice();
            SQL);
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['company_id']);
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
        });
    }
};
