<?php

namespace App\Http\Controllers\Api\StockManager;

use App\Services\AuditService;
use App\Services\ProductCostService;
use Illuminate\Http\Request;

/**
 * Mobile twin of Stock Administration → Unit Costs.
 *
 * Only the HQ Mikocheni Stock Manager (and a Super Admin session) may read or
 * write it; every other branch manager gets a 403. The rows come from
 * `product_costs`, which no branch-facing screen queries, so a cost can never
 * reach a branch through this endpoint.
 */
class SmUnitCostController extends SmBaseController
{
    public function index(Request $request)
    {
        $this->assertAccess($request);

        $costs = new ProductCostService($this->supabase);
        $pending = $this->decorate($costs->pending());
        $assigned = $this->decorate($costs->assigned());

        return response()->json([
            'pending' => $pending,
            'assigned' => $assigned,
            'counts' => [
                'pending' => count($pending),
                'assigned' => count($assigned),
            ],
            'can_manage_unit_costs' => true,
        ]);
    }

    public function update(Request $request, int $product)
    {
        $this->assertAccess($request);

        $validated = $request->validate([
            'unit_cost' => 'required|numeric|min:0',
            'selling_price' => 'nullable|numeric|min:0',
        ]);

        $productRow = $this->supabase->find('products', $product, 'id,name');
        if (! $productRow) {
            abort(404, 'Product not found.');
        }

        $costs = new ProductCostService($this->supabase);
        $before = $costs->forProduct($product);
        $staff = $this->user($request);

        $costs->assignUnitCost($product, (float) $validated['unit_cost'], $staff['id'] ?? null);

        if (array_key_exists('selling_price', $validated) && $validated['selling_price'] !== null) {
            $costs->updateSellingPrice($product, (float) $validated['selling_price']);
        }

        (new AuditService)->recordCriticalAction(
            'unit_cost_assigned',
            'unit_cost_assigned',
            'Unit Cost Assigned',
            'Unit cost for product '.($productRow['name'] ?? ('#'.$product))
                .' set to '.number_format((float) $validated['unit_cost']).' TZS.',
            ['product_id' => $product, 'unit_cost' => (float) $validated['unit_cost']],
            'products',
            (string) $product,
            ['unit_cost' => $before['unit_cost'] ?? null],
            ['unit_cost' => (float) $validated['unit_cost']]
        );

        return response()->json([
            'message' => 'Unit cost saved for '.($productRow['name'] ?? 'the product').'.',
            'row' => $this->decorate([$costs->forProduct($product) ?? []])[0] ?? null,
        ]);
    }

    /** Unit Costs is never available to a branch manager. */
    private function assertAccess(Request $request): void
    {
        if (! ProductCostService::canManageUnitCosts($this->user($request))) {
            abort(403, 'Unit costs are reserved for the HQ Mikocheni stock manager.');
        }
    }

    /**
     * Flatten the embedded product/branch, matching the website module.
     *
     * @param  array<int, array>  $rows
     * @return array<int, array>
     */
    private function decorate(array $rows): array
    {
        return array_values(array_map(function ($row) {
            $product = is_array($row['product'] ?? null) ? $row['product'] : [];
            $branch = is_array($row['branch'] ?? null) ? $row['branch'] : [];

            $images = $product['images'] ?? [];
            $firstImage = null;
            if (is_array($images) && $images !== []) {
                $first = $images[0];
                $firstImage = is_array($first) ? ($first['image_url'] ?? null) : ($first->image_url ?? null);
            }

            return [
                'product_id' => (int) ($row['product_id'] ?? 0),
                'product_name' => trim((string) ($product['name'] ?? ('Product #'.($row['product_id'] ?? '')))),
                'product_brand' => (string) ($product['brand'] ?? ''),
                'product_category' => (string) ($product['category'] ?? ''),
                'product_image' => $firstImage,
                'branch_name' => (string) ($branch['name'] ?? '—'),
                'registered_at' => $row['created_at'] ?? null,
                'selling_price' => ($row['selling_price'] ?? null) !== null ? (float) $row['selling_price'] : null,
                'unit_cost' => ($row['unit_cost'] ?? null) !== null ? (float) $row['unit_cost'] : null,
                'unit_cost_assigned_at' => $row['unit_cost_assigned_at'] ?? null,
                'last_updated' => $row['updated_at'] ?? null,
            ];
        }, $rows));
    }
}
