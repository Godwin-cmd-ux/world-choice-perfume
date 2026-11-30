<?php

namespace App\Http\Controllers\StockManager;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\ProductCostService;
use App\Services\UnitCostNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Stock Administration → Unit Costs, for HQ Mikocheni.
 *
 * Pending products have no unit cost yet; assigned products have one. The
 * route group is guarded by the unit-cost.access middleware, and every query
 * here selects from `product_costs`, which no branch-facing page reads.
 */
class UnitCostController extends Controller
{
    private ProductCostService $costs;

    public function __construct()
    {
        $this->costs = new ProductCostService();
    }

    public function index()
    {
        // Post any alert whose server-side deadline has passed before listing.
        (new UnitCostNotificationService())->sync();

        $pending = $this->decorate($this->costs->pending(), true);
        $assigned = $this->decorate($this->costs->assigned(), false);

        return view('stock-manager.unit-costs.index', [
            'pending' => $pending,
            'assigned' => $assigned,
            'overdueCount' => count(array_filter($pending, fn ($row) => $row['overdue'])),
            'deadlineHours' => ProductCostService::NOTIFICATION_AFTER_HOURS,
        ]);
    }

    public function update(Request $request, $product)
    {
        $validated = $request->validate([
            'unit_cost' => 'required|numeric|min:0',
        ]);

        $productId = (int) $product;
        $productRow = (new \App\Services\SupabaseService())->find('products', $productId, 'id,name');
        if (!$productRow) {
            abort(404);
        }

        $before = $this->costs->forProduct($productId);

        $this->costs->assignUnitCost(
            $productId,
            (float) $validated['unit_cost'],
            auth()->user()->supabase_id ?? auth()->id()
        );

        (new AuditService())->recordCriticalAction(
            'unit_cost_assigned',
            'unit_cost_assigned',
            'Unit Cost Assigned',
            'Unit cost for product ' . ($productRow['name'] ?? ('#' . $productId))
                . ' set to ' . number_format((float) $validated['unit_cost']) . ' TZS.',
            ['product_id' => $productId, 'unit_cost' => (float) $validated['unit_cost']],
            'products',
            (string) $productId,
            ['unit_cost' => $before['unit_cost'] ?? null],
            ['unit_cost' => (float) $validated['unit_cost']]
        );

        return redirect()->route('stock-manager.unit-costs.index')
            ->with('success', 'Unit cost saved for ' . ($productRow['name'] ?? 'the product') . '.');
    }

    /**
     * Flatten the embedded product/branch, add a server-computed countdown and
     * the first image. The raw payload never leaves this module.
     *
     * @param  array<int, array>  $rows
     * @return array<int, array>
     */
    private function decorate(array $rows, bool $pending): array
    {
        $now = now()->getTimestamp();

        return array_map(function ($row) use ($now, $pending) {
            $product = is_array($row['product'] ?? null) ? $row['product'] : [];
            $branch = is_array($row['branch'] ?? null) ? $row['branch'] : [];

            $images = $product['images'] ?? [];
            $firstImage = null;
            if (is_array($images) && $images !== []) {
                $first = $images[0];
                $firstImage = is_array($first) ? ($first['image_url'] ?? null) : ($first->image_url ?? null);
            }

            $due = $row['notification_due_at'] ?? null;
            $dueTimestamp = $due ? Carbon::parse($due)->getTimestamp() : null;
            $remaining = $pending && $dueTimestamp !== null ? max(0, $dueTimestamp - $now) : null;

            return [
                'product_id' => (int) ($row['product_id'] ?? 0),
                'product_name' => trim((string) ($product['name'] ?? ('Product #' . ($row['product_id'] ?? '')))),
                'product_category' => (string) ($product['category'] ?? ''),
                'product_image' => $firstImage,
                'branch_name' => (string) ($branch['name'] ?? '—'),
                'registered_at' => $row['created_at'] ?? null,
                'selling_price' => $row['selling_price'] !== null ? (float) $row['selling_price'] : null,
                'unit_cost' => $row['unit_cost'] !== null ? (float) $row['unit_cost'] : null,
                'unit_cost_assigned_at' => $row['unit_cost_assigned_at'] ?? null,
                'last_updated' => $row['updated_at'] ?? null,
                'due_at' => $due,
                'due_timestamp' => $dueTimestamp,
                'remaining_seconds' => $remaining,
                'overdue' => $pending && $dueTimestamp !== null && $dueTimestamp <= $now,
                'notified' => !empty($row['notified_at']),
            ];
        }, $rows);
    }
}
