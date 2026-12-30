<?php

namespace App\Services;

use App\Support\BranchAccess;
use App\Support\BranchCategory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;

class StockManagerScope
{
    // The exceptions live in BranchAccess; these stay as named constants
    // because the rest of the app reads them.
    public const HQ_BRANCH_NAME = BranchAccess::HEAD_QUARTERS;
    public const KINONDONI_BRANCH_NAME = BranchAccess::KINONDONI;

    private SupabaseService $supabase;

    public function __construct(?SupabaseService $supabase = null)
    {
        $this->supabase = $supabase ?? new SupabaseService();
    }

    public function user(): ?Authenticatable
    {
        return Auth::user();
    }

    public function branchName(?int $branchId): ?string
    {
        if (!$branchId) {
            return null;
        }

        $rows = $this->supabase->query('branches', [
            'select' => 'id,name',
            'id' => "eq.{$branchId}",
            'limit' => 1,
        ]);

        return $rows[0]['name'] ?? null;
    }

    /**
     * Resolve a map of branch id => name for a set of branch ids.
     */
    public function branchNameMap(array $ids): array
    {
        $map = [];
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => (int) $id, $ids), fn ($id) => $id > 0)));

        if (empty($ids)) {
            return $map;
        }

        $rows = $this->supabase->query('branches', [
            'select' => 'id,name',
            'id' => 'in.(' . implode(',', $ids) . ')',
        ]);

        foreach ($rows as $b) {
            $map[(int) $b['id']] = $b['name'];
        }

        return $map;
    }

    private function isStockManager(): bool
    {
        return ($this->user()->role ?? null) === 'stock_manager';
    }

    private function matches(string $branchName, string $target): bool
    {
        return mb_strtolower(trim($branchName)) === mb_strtolower(trim($target));
    }

    /**
     * The Kinondoni branch stock manager is the only one allowed to monitor
     * other branches.
     */
    public function isKinondoniStockManager(): bool
    {
        if (!$this->isStockManager()) {
            return false;
        }

        $name = $this->branchName((int) ($this->user()?->branch_id ?? 0));

        return $name !== null && $this->matches($name, self::KINONDONI_BRANCH_NAME);
    }

    public function isSuperAdmin(): bool
    {
        return auth()->check() && auth()->user()->role === 'super_admin';
    }

    /**
     * Users who may monitor other branches read-only: the Kinondoni branch
     * stock manager and the Super Admin.
     */
    public function isCrossBranchMonitor(): bool
    {
        return $this->isKinondoniStockManager() || $this->isSuperAdmin();
    }

    /**
     * The branch's category, read from the branches row.
     *
     * A missing value means the column has not been added to the database yet,
     * and a branch with no category is the baseline.
     */
    public function branchCategory(?int $branchId): ?string
    {
        if (!$branchId) {
            return null;
        }

        $rows = $this->supabase->query('branches', [
            // select=* rather than an explicit column list: until the
            // category column exists, naming it here would fail the whole
            // query and take the stock screens down with it.
            'select' => '*',
            'id' => "eq.{$branchId}",
            'limit' => 1,
        ]);

        return $rows[0]['category'] ?? null;
    }

    /**
     * A products-based branch works with product stock and one bottle size:
     * 10ml. Oil fragrance and bottle accessories stay closed to its stock
     * manager.
     *
     * This is the branch's CATEGORY, not its name. It used to be the name, which
     * meant only Head Quarters-Mikocheni could ever have it; now a branch
     * created as products-based behaves the same way without being called that.
     */
    public function isProductsOnlyStockManager(): bool
    {
        if (!$this->isStockManager()) {
            return false;
        }

        return $this->branchCategoryIsProductsBased((int) ($this->user()?->branch_id ?? 0));
    }

    /**
     * Bottle Stock is available to every branch category now: autonomous
     * branches use every supported volume, products-based branches use 10ml
     * only. Super Admin keeps the access it always had.
     */
    public function canManageBottleStock(?int $branchId = null): bool
    {
        if (!$this->isStockManager()) {
            return true;
        }

        // Valid categories are autonomous and products_based; both may use
        // Bottle Stock, with the volume list narrowed by allowedBottleVolumes().
        return true;
    }

    /** Oil fragrance is a full-branch (autonomous) module only. */
    public function canManageOilFragranceStock(?int $branchId = null): bool
    {
        if (!$this->isStockManager()) {
            return true;
        }

        return !$this->branchCategoryIsProductsBased($branchId ?? (int) ($this->user()?->branch_id ?? 0));
    }

    /** Bottle accessories are a full-branch (autonomous) module only. */
    public function canManageBottleAccessoriesStock(?int $branchId = null): bool
    {
        return $this->canManageOilFragranceStock($branchId);
    }

    /**
     * Bottle transfers are still a full-branch operation. A products-based
     * branch keeps its own 10ml stock but does not send or receive transfers.
     */
    public function canTransferBottleStock(?int $branchId = null): bool
    {
        return $this->canManageOilFragranceStock($branchId);
    }

    /** True when this branch belongs to the products + 10ml bottles category. */
    public function branchIsProductsBased(?int $branchId = null): bool
    {
        return $this->branchCategoryIsProductsBased($branchId ?? (int) ($this->user()?->branch_id ?? 0));
    }

    /**
     * Volumes the bottle module may show/change for a branch. Products-based
     * branches (Head Quarters-Mikocheni and any branch created like it) handle
     * 10ml and nothing else.
     *
     * @return string[]
     */
    public function allowedBottleVolumes(?int $branchId = null): array
    {
        return $this->branchCategoryIsProductsBased($branchId ?? (int) ($this->user()?->branch_id ?? 0))
            ? ['10ml']
            : ['6ml', '10ml', '12ml', '30ml', '50ml', '100ml'];
    }

    /** Branches that use the 100ml plastic bottle and may stock it in. */
    public const PLASTIC_100ML_BRANCHES = ['kinondoni branch', 'dodoma branch'];

    /**
     * True when the branch may use the 100ml (Plastic) bottle variety.
     * Only Kinondoni and Dodoma use it; every other branch keeps the glass
     * 100ml varieties.
     */
    public function allowsPlastic100ml(?int $branchId = null): bool
    {
        $branchId = $branchId ?? (int) ($this->user()?->branch_id ?? 0);
        $name = $this->branchName($branchId);

        if ($name === null) {
            return false;
        }

        return in_array(mb_strtolower(trim($name)), self::PLASTIC_100ML_BRANCHES, true);
    }

    /**
     * The same allowlist as plain integers, the form BottleStockService uses.
     *
     * @return int[]
     */
    public function allowedBottleVolumeNumbers(?int $branchId = null): array
    {
        return array_map(fn ($label) => (int) $label, $this->allowedBottleVolumes($branchId));
    }

    private function branchCategoryIsProductsBased(?int $branchId): bool
    {
        if (!$branchId) {
            return false;
        }

        return BranchCategory::from($this->branchCategory($branchId)) === BranchCategory::PRODUCTS_BASED;
    }

    /**
     * Branch id of the Kinondoni branch — the depot whose empty bottles the
     * Head Quarters stock manager uses to bottle oil fragrances.
     */
    public function kinondoniBranchId(): ?int
    {
        $rows = $this->supabase->query('branches', [
            'select' => 'id,name',
            'name' => 'eq.' . self::KINONDONI_BRANCH_NAME,
            'limit' => 1,
        ]);

        $id = (int) ($rows[0]['id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    // ========================
    // Cross-branch context
    // ========================

    public function enterBranch(int $branchId): void
    {
        if ($this->isSuperAdmin()) {
            session(['cross_branch_id' => $branchId]);
        } elseif ($this->isKinondoniStockManager() && $branchId !== (int) ($this->user()->branch_id ?? 0)) {
            session(['cross_branch_id' => $branchId]);
        }
    }

    public function exitBranch(): void
    {
        session()->forget('cross_branch_id');
    }

    /**
     * Branch id in use by the current pages. Defaults to the manager's own
     * branch unless he has entered a cross-branch monitoring session.
     */
    public function activeBranchId(): int
    {
        if ($this->isCrossBranchMonitor() && !empty(session('cross_branch_id'))) {
            return (int) session('cross_branch_id');
        }

        return (int) ($this->user()->branch_id ?? 0);
    }

    public function activeBranchName(): ?string
    {
        return $this->branchName($this->activeBranchId());
    }

    /**
     * True while the Kinondoni stock manager is actively monitoring another
     * branch. All writes are blocked during this state.
     */
    public function inCrossBranchMode(): bool
    {
        return $this->isCrossBranchMonitor() && !empty(session('cross_branch_id'));
    }

    /**
     * Apply the active branch filter for a query.
     */
    public function branchParams(array $params): array
    {
        $params['branch_id'] = 'eq.' . $this->activeBranchId();

        return $params;
    }
}