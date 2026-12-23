<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A sale for an earlier day can be entered today. The reason for the delay is
 * kept on the sale; the sale date itself lives in sales.created_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales') && ! Schema::hasColumn('sales', 'delay_reason')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->string('delay_reason', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'delay_reason')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('delay_reason');
            });
        }
    }
};
