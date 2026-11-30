<?php

namespace App\Services;

use App\Support\BranchAccess;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Product-level unit cost and selling price.
 *
 * The values live in `product_costs`, one row per product, and nowhere else is
 * authoritative. They are deliberately NOT columns on `products`: products are
 * returned with `select '*'` by the shop, the public API, branch screens and
 * the mobile app, so a cost column there would leak to every branch and every
 * visitor. This table is only queried by the Products module and the HQ Unit
 * Costs module, both of which apply the access rule below.
 */
class ProductCostService
{
    /** Hours a registered product may wait before HQ is notified. */
    public const NOTIFICATION_AFTER_HOURS = 48;

    private SupabaseService $supabase;

    public function __construct(?SupabaseService $supabase = null)
    {
        $this->supabase = $supabase ?? new SupabaseService();
    }

    /**
     * Unit costs belong to the HQ Mikocheni Stock Manager and the Super
     * Administrator. This is the single rule every entry point asks, so the
     * web module, the product forms and the API cannot disagree.
     */
    public static function canManageUnitCosts(Authenticatable|array|null $user = null): bool
    {
        $user = $user ?? auth()->user();

        if ($user === null) {
            return false;
        }

        // The stateless API resolves the staff row into an array; the website
        // passes the Eloquent user. Both answer the same rule.
        $role = is_array($user) ? ($user['role'] ?? null) : ($user->role ?? null);
        $branchId = is_array($user) ? ($user['branch_id'] ?? 0) : ($user->branch_id ?? 0);

        if ($role === 'super_admin') {
            return true;
        }

        return $role === 'stock_manager'
            && (int) $branchId === BranchAccess::HEAD_QUARTERS_ID;
    }

    /** One product's cost row, or null when it has never been registered. */
    public function forProduct(int $productId): ?array
    {
        if ($productId <= 0) {
            return null;
        }

        return $this->supabase->findOne('product_costs', ['product_id' => $productId]);
    }

    /**
     * Cost rows for a set of products, keyed by product id.
     *
     * @param  array<int, int|string>  $productIds
     * @return array<int, array>
     */
    public function forProducts(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), fn ($id) => $id > 0)));

        if ($ids === []) {
            return [];
        }

        $rows = $this->supabase->query('product_costs', [
            'select' => '*',
            'product_id' => 'in.(' . implode(',', $ids) . ')',
        ]);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) ($row['product_id'] ?? 0)] = $row;
        }

        return $map;
    }

    /** The product's selling price, falling back to 0 when none is set. */
    public function sellingPriceFor(int $productId): float
    {
        $row = $this->forProduct($productId);

        return (float) ($row['selling_price'] ?? 0);
    }

    /**
     * The product's unit cost, falling back to 0 when HQ has not assigned one.
     * Only callers allowed to handle costs (HQ/Super Admin, or server-side
     * inventory code that needs a number) should read this.
     */
    public function unitCostFor(int $productId): float
    {
        $row = $this->forProduct($productId);

        return (float) ($row['unit_cost'] ?? 0);
    }

    /** Whether a product still waits for a unit cost. */
    public function isPending(int $productId): bool
    {
        $row = $this->forProduct($productId);

        return $row === null || ($row['unit_cost_assigned_at'] ?? null) === null;
    }

    /**
     * Record the pricing of a product that has just been created.
     *
     * Only an authorized user's unit cost is stored; a branch manager's value
     * is ignored even if it is posted, and the product enters the pending
     * queue with a server-side deadline.
     */
    public function registerProduct(
        int $productId,
        ?float $sellingPrice,
        ?float $unitCost,
        ?int $registeredBranchId,
        int|string|null $assignedBy = null,
        bool $canManageUnitCosts = false
    ): array {
        $now = now();
        $cost = $canManageUnitCosts ? $this->cleanMoney($unitCost) : null;

        return $this->upsert($productId, [
            'selling_price' => $this->cleanMoney($sellingPrice),
            'unit_cost' => $cost,
            'registered_branch_id' => $registeredBranchId ?: null,
            'unit_cost_assigned_at' => $cost !== null ? $now : null,
            'unit_cost_assigned_by' => $cost !== null ? (int) $assignedBy : null,
            'notification_due_at' => $cost === null ? $now->copy()->addHours(self::NOTIFICATION_AFTER_HOURS) : null,
        ]);
    }

    /** Keep the centralized selling price current when a product is edited. */
    public function updateSellingPrice(int $productId, ?float $sellingPrice, ?int $registeredBranchId = null): array
    {
        $update = ['selling_price' => $this->cleanMoney($sellingPrice)];

        if ($this->forProduct($productId) === null) {
            $update['registered_branch_id'] = $registeredBranchId ?: null;
            $update['unit_cost'] = null;
            $update['unit_cost_assigned_at'] = null;
            $update['notification_due_at'] = now()->addHours(self::NOTIFICATION_AFTER_HOURS);
        }

        return $this->upsert($productId, $update);
    }

    /** HQ (or Super Admin) assigns or corrects a product's unit cost. */
    public function assignUnitCost(int $productId, float $unitCost, int|string|null $assignedBy = null): array
    {
        $now = now();

        return $this->upsert($productId, [
            'unit_cost' => $this->cleanMoney($unitCost) ?? 0,
            'unit_cost_assigned_at' => $now,
            'unit_cost_assigned_by' => (int) $assignedBy,
            'notification_due_at' => null,
        ]);
    }

    /**
     * Products waiting for a cost, newest first, with the registering branch
     * and its first image attached for the queue.
     *
     * @return array<int, array>
     */
    public function pending(): array
    {
        $rows = $this->supabase->query('product_costs', [
            'select' => '*, product:products(id,name,brand,category,created_at,is_active,images:product_images(image_url)), branch:branches(id,name)',
            'unit_cost_assigned_at' => 'is.null',
            'order' => 'created_at.asc',
            'limit' => 500,
        ]);

        return array_values(array_filter($rows, fn ($row) => $this->hasProduct($row)));
    }

    /**
     * Products whose cost has been assigned, most recently updated first.
     *
     * @return array<int, array>
     */
    public function assigned(): array
    {
        $rows = $this->supabase->query('product_costs', [
            'select' => '*, product:products(id,name,brand,category,created_at,is_active,images:product_images(image_url)), branch:branches(id,name)',
            'unit_cost_assigned_at' => 'not.is.null',
            'order' => 'unit_cost_assigned_at.desc',
            'limit' => 500,
        ]);

        return array_values(array_filter($rows, fn ($row) => $this->hasProduct($row)));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array
     */
    private function upsert(int $productId, array $attributes): array
    {
        $existing = $this->forProduct($productId);
        $now = now()->toIso8601String();

        if ($existing) {
            $update = array_merge($attributes, ['updated_at' => $now]);
            $this->supabase->update('product_costs', $update, ['id' => $existing['id']]);

            return $this->forProduct($productId) ?? $existing;
        }

        $insert = array_merge([
            'product_id' => $productId,
            'created_at' => $now,
        ], $attributes, ['updated_at' => $now]);

        $created = $this->supabase->insert('product_costs', $insert);

        // A concurrent request may have created the row first; the unique
        // product_id index rejects the duplicate and we reuse that row.
        return $created ?? ($this->forProduct($productId) ?? []);
    }

    private function hasProduct(array $row): bool
    {
        $product = $row['product'] ?? null;

        return is_array($product) ? ($product['id'] ?? null) !== null : $product !== null;
    }

    private function cleanMoney(?float $value): ?float
    {
        if ($value === null) {
            return null;
        }

        return round(max(0, $value), 2);
    }
}
