<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Central, product-level pricing.
 *
 * Unit cost and selling price used to live on each branch_stock row, which
 * meant every branch kept its own copy and any branch admin could read the
 * cost. This table makes the product record the single place they are set.
 *
 * The existing branch_stock columns stay where they are: stock movements,
 * transfers and sales were recorded against those values, and rewriting them
 * would change historical profit figures. New product entries take their
 * prices from here.
 *
 * `unit_cost_assigned_at` is what the HQ Unit Costs module treats as
 * "assigned": a row with a null value is still waiting for a cost. Every
 * product that existed before this feature is backfilled as assigned, using
 * the best cost already recorded for it, so deploying this migration does not
 * drop the whole legacy catalogue into the pending queue.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('product_costs')) {
            Schema::create('product_costs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();
                // Null until HQ Mikocheni assigns it.
                $table->decimal('unit_cost', 12, 2)->nullable();
                $table->decimal('selling_price', 12, 2)->nullable();
                // Branch that registered the product, for the HQ queue.
                $table->foreignId('registered_branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->timestamp('unit_cost_assigned_at')->nullable();
                $table->unsignedBigInteger('unit_cost_assigned_by')->nullable();
                // Server-side deadline for the pending-cost notification.
                $table->timestamp('notification_due_at')->nullable();
                $table->timestamp('notified_at')->nullable();
                $table->timestamps();

                $table->index('unit_cost_assigned_at');
            });
        }

        $this->backfillExistingProducts();
    }

    public function down(): void
    {
        Schema::dropIfExists('product_costs');
    }

    /**
     * Give every product that already exists a row marked as assigned.
     *
     * The cost and price come from the product's newest branch_stock row (or
     * the legacy products.unit_cost when that column still carries a value).
     * A product with no recorded cost gets 0 rather than null: it pre-dates
     * this workflow, so it belongs in the Assigned list where HQ can correct
     * it, not in the pending queue.
     */
    private function backfillExistingProducts(): void
    {
        if (!Schema::hasTable('products') || !Schema::hasTable('branch_stock')) {
            return;
        }

        $now = now();
        $hasLegacyUnitCost = Schema::hasColumn('products', 'unit_cost');

        DB::table('products')->orderBy('id')->chunkById(200, function ($products) use ($now, $hasLegacyUnitCost) {
            foreach ($products as $product) {
                $productId = (int) $product->id;

                $exists = DB::table('product_costs')->where('product_id', $productId)->exists();
                if ($exists) {
                    continue;
                }

                $stock = DB::table('branch_stock')
                    ->where('product_id', $productId)
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id')
                    ->first();

                $unitCost = 0.0;
                if ($hasLegacyUnitCost && (float) ($product->unit_cost ?? 0) > 0) {
                    $unitCost = (float) $product->unit_cost;
                } elseif ($stock && (float) ($stock->buying_cost ?? 0) > 0) {
                    $unitCost = (float) $stock->buying_cost;
                }

                $sellingPrice = $stock && (float) ($stock->selling_price ?? 0) > 0
                    ? (float) $stock->selling_price
                    : null;

                DB::table('product_costs')->insert([
                    'product_id' => $productId,
                    'unit_cost' => $unitCost,
                    'selling_price' => $sellingPrice,
                    'registered_branch_id' => $stock->branch_id ?? null,
                    'unit_cost_assigned_at' => $now,
                    'unit_cost_assigned_by' => null,
                    'notification_due_at' => null,
                    'notified_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        });
    }
};
