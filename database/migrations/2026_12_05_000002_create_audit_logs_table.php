<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Append-only record of who did what: issuing, credentials, team, integrations and platform actions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('api_token_id')->nullable()->constrained('api_tokens')->nullOnDelete();
            // Snapshot of who acted, kept even if the user or token is later removed.
            $table->string('actor', 255);
            $table->string('action', 60);
            $table->string('description', 255);
            $table->string('subject_type', 60)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['company_id', 'created_at']);
            $table->index(['action', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            // Rows may lose their user/company link when those are deleted (ON DELETE SET NULL), nothing else.
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION audit_logs_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' THEN
                        RAISE EXCEPTION 'La bitácora de auditoría no se puede borrar.';
                    END IF;
                    IF NEW.action IS DISTINCT FROM OLD.action OR NEW.description IS DISTINCT FROM OLD.description
                        OR NEW.metadata::text IS DISTINCT FROM OLD.metadata::text OR NEW.created_at IS DISTINCT FROM OLD.created_at
                        OR NEW.ip IS DISTINCT FROM OLD.ip OR NEW.actor IS DISTINCT FROM OLD.actor OR NEW.subject_id IS DISTINCT FROM OLD.subject_id THEN
                        RAISE EXCEPTION 'La bitácora de auditoría no se puede modificar.';
                    END IF;
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER audit_logs_append_only
                    BEFORE UPDATE OR DELETE ON audit_logs
                    FOR EACH ROW EXECUTE FUNCTION audit_logs_append_only();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS audit_logs_append_only ON audit_logs; DROP FUNCTION IF EXISTS audit_logs_append_only();');
        }

        Schema::dropIfExists('audit_logs');
    }
};
