<?php

namespace Tests\Unit;

use App\Support\BranchAccess;
use Tests\TestCase;

/** Orders access: any branch staff account with a branch, and Super Admin everywhere. */
class OrdersBranchAccessTest extends TestCase
{
    public function test_the_head_quarters_branch_can_use_orders_in_every_staff_role(): void
    {
        foreach (['branch_admin', 'cashier', 'seller', 'customer_care', 'stock_manager'] as $role) {
            $this->assertTrue(
                BranchAccess::canAccessOrders(BranchAccess::HEAD_QUARTERS_ID, $role),
                "{$role} at HQ should keep Orders"
            );
        }
    }

    public function test_branch_staff_get_orders_for_their_own_branch(): void
    {
        foreach ([3, 9, 11] as $branchId) {
            $this->assertTrue(
                BranchAccess::canAccessOrders($branchId, 'cashier'),
                'Branch ' . $branchId . ' staff should get Orders for their own branch'
            );
        }
    }

    public function test_an_account_without_a_branch_does_not_get_orders(): void
    {
        $this->assertFalse(BranchAccess::canAccessOrders(null, 'cashier'));
    }

    public function test_super_admin_keeps_the_company_wide_view_from_every_branch(): void
    {
        foreach ([3, 9, 10, null] as $branchId) {
            $this->assertTrue(
                BranchAccess::canAccessOrders($branchId, 'super_admin'),
                'Super Admin should keep Orders from ' . var_export($branchId, true)
            );
        }
    }
}
