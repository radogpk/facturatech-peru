<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every document remembers the SUNAT environment it was issued in. Test documents from beta must not
 * use up production numbers, be counted as sales or quota, collide with a real order's external id,
 * or be sent to production if they are still queued when the company switches environments.
 */
return new class extends Migration
{
    private const FROZEN = [
        'company_id', 'customer_id', 'doc_type', 'series', 'number', 'issue_date', 'currency', 'operation_type',
        'subtotal', 'igv', 'total', 'hash_cpe', 'qr_payload', 'xml_path', 'related_invoice_id',
        'credit_note_reason_code', 'credit_note_reason_desc', 'detraction_code', 'detraction_percent',
        'detraction_amount', 'detraction_account', 'public_token', 'external_id',
    ];

    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('sunat_env', 10)->default('beta')->after('company_id');
        });

        $pgsql = DB::getDriverName() === 'pgsql';
        if ($pgsql) {
            DB::statement('ALTER TABLE invoices DISABLE TRIGGER invoices_protect_issued');
        }
        // Existing documents were issued in the environment their company is in today.
        DB::statement('UPDATE invoices SET sunat_env = (SELECT sunat_env FROM companies WHERE companies.id = invoices.company_id)');
        if ($pgsql) {
            DB::statement('ALTER TABLE invoices ENABLE TRIGGER invoices_protect_issued');
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'series', 'number']);
            $table->unique(['company_id', 'sunat_env', 'series', 'number']);
            $table->dropUnique(['company_id', 'external_id']);
            $table->unique(['company_id', 'sunat_env', 'external_id']);
        });

        if ($pgsql) {
            $this->protect([...self::FROZEN, 'sunat_env']);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->protect(self::FROZEN);
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'sunat_env', 'external_id']);
            $table->unique(['company_id', 'external_id']);
            $table->dropUnique(['company_id', 'sunat_env', 'series', 'number']);
            $table->unique(['company_id', 'series', 'number']);
            $table->dropColumn('sunat_env');
        });
    }

    /** Same function as 2026_12_05_000001, with the given frozen columns. */
    private function protect(array $columns): void
    {
        $changed = collect($columns)->map(fn (string $column) => "NEW.{$column} IS DISTINCT FROM OLD.{$column}")->implode(' OR ');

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
