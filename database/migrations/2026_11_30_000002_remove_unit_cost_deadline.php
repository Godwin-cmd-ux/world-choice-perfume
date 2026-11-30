<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit costs no longer have a deadline: pending products simply wait until HQ
 * assigns a cost, and no time-based notification is scheduled. The two columns
 * that only existed for that workflow are removed here. The 000001 migration
 * still creates them so it stays valid on a database where it already ran;
 * this migration removes them either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_costs')) {
            return;
        }

        Schema::table('product_costs', function (Blueprint $table) {
            if (Schema::hasColumn('product_costs', 'notification_due_at')) {
                $table->dropColumn('notification_due_at');
            }
            if (Schema::hasColumn('product_costs', 'notified_at')) {
                $table->dropColumn('notified_at');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('product_costs')) {
            return;
        }

        Schema::table('product_costs', function (Blueprint $table) {
            if (!Schema::hasColumn('product_costs', 'notification_due_at')) {
                $table->timestamp('notification_due_at')->nullable();
            }
            if (!Schema::hasColumn('product_costs', 'notified_at')) {
                $table->timestamp('notified_at')->nullable();
            }
        });
    }
};
