<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Invoice support — additive only.
 *
 *  - sales.order_id links a sale to the order it was generated from. The
 *    unique index is the database-level guard that one order can never
 *    produce two sales, whatever the application does.
 *  - sale_items.product_name / order_items.product_name keep the product name
 *    as it was at the moment of the transaction, so a renamed or deleted
 *    product never changes an old invoice. Historical rows keep NULL and the
 *    invoice falls back to the current catalogue name.
 *
 * Nothing is dropped, renamed or rewritten. Every step is reversible.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales') && !Schema::hasColumn('sales', 'order_id')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->unsignedBigInteger('order_id')->nullable()->after('customer_id');
                $table->index('order_id', 'sales_order_id_index');
            });
        }

        // A partial unique index (WHERE order_id IS NOT NULL) so the many
        // counter sales with no order are never treated as duplicates.
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'order_id')) {
            $driver = Schema::getConnection()->getDriverName();
            if ($driver === 'pgsql') {
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS sales_order_id_unique ON sales (order_id) WHERE order_id IS NOT NULL');
            } elseif ($driver === 'sqlite') {
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS sales_order_id_unique ON sales (order_id) WHERE order_id IS NOT NULL');
            }
        }

        if (Schema::hasTable('sale_items') && !Schema::hasColumn('sale_items', 'product_name')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->string('product_name')->nullable()->after('product_id');
            });
        }

        if (Schema::hasTable('order_items') && !Schema::hasColumn('order_items', 'product_name')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->string('product_name')->nullable()->after('product_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            $driver = Schema::getConnection()->getDriverName();
            if (in_array($driver, ['pgsql', 'sqlite'], true)) {
                DB::statement('DROP INDEX IF EXISTS sales_order_id_unique');
            }
            Schema::table('sales', function (Blueprint $table) {
                $table->dropIndex('sales_order_id_index');
                $table->dropColumn('order_id');
            });
        }

        if (Schema::hasTable('sale_items') && Schema::hasColumn('sale_items', 'product_name')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropColumn('product_name');
            });
        }

        if (Schema::hasTable('order_items') && Schema::hasColumn('order_items', 'product_name')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropColumn('product_name');
            });
        }
    }
};
