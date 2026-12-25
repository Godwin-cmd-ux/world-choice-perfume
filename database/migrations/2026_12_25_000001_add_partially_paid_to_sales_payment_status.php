<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The sales.payment_status column is a Postgres enum on existing databases.
 * Partial payment needs the value "partially_paid". Adding an enum value is
 * additive: existing rows and the old values stay unchanged.
 */
return new class extends Migration
{
    /** Postgres enum changes must not run inside a transaction. */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $type = DB::selectOne(
            "SELECT t.oid FROM pg_type t WHERE t.typname = 'payment_status' AND t.typtype = 'e' LIMIT 1"
        );

        if (! $type) {
            return;
        }

        // The application role may not own the enum type. When the value is
        // already present (added by the database owner) there is nothing to do.
        $exists = DB::selectOne(
            "SELECT 1 AS ok FROM pg_enum e JOIN pg_type t ON e.enumtypid = t.oid WHERE t.typname = 'payment_status' AND e.enumlabel = 'partially_paid' LIMIT 1"
        );

        if (! $exists) {
            DB::statement("ALTER TYPE payment_status ADD VALUE IF NOT EXISTS 'partially_paid'");
        }
    }

    public function down(): void
    {
        // Postgres cannot remove a single value from an enum type.
    }
};
