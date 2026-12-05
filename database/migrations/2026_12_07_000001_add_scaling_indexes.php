<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the queries that grow with every document issued: foreign keys (PostgreSQL does not
 * index them on its own, so loading a document's lines or its credit notes scanned the whole table)
 * and the per-company listings, quota and monthly figures.
 */
return new class extends Migration
{
    private const INDEXES = [
        'invoices' => [
            ['company_id', 'id'],                         // listing, newest first
            ['company_id', 'sunat_env', 'issued_at'],     // monthly quota, dashboard and platform figures
            ['company_id', 'sunat_env', 'issue_date'],    // sales report
            ['company_id', 'sunat_status'],               // dashboard counters
            ['issued_at'],                                // platform monthly figures across companies
            ['customer_id'],
            ['related_invoice_id'],                       // credit notes of a document
            ['quotation_id'],
            ['service_order_id'],
        ],
        'invoice_items' => [['invoice_id'], ['source_item_id'], ['item_id']],
        'quotations' => [['company_id', 'id'], ['customer_id'], ['service_order_id']],
        'quotation_items' => [['quotation_id'], ['item_id']],
        'service_orders' => [['company_id', 'id'], ['customer_id']],
        'customers' => [['company_id', 'name']],
        'users' => [['company_id']],
        'api_tokens' => [['company_id'], ['created_by']],
        'audit_logs' => [['user_id'], ['api_token_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->index($columns);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes) {
                foreach ($indexes as $columns) {
                    $blueprint->dropIndex($columns);
                }
            });
        }
    }
};
