<?php

namespace App\Services\Invoices;

use App\Support\BranchAccess;

/**
 * Who may download which invoice.
 *
 * Mirrors the visibility rules each role already has for its sales and orders
 * pages: a role only gets an invoice for a transaction it is allowed to open in
 * the app. Checked on the server for every request — the button in the page is
 * only a convenience.
 */
class InvoiceAccess
{
    /**
     * @param  array  $user  ['id' => staff id, 'role' => role, 'branch_id' => own branch]
     */
    public static function canSale(array $user, array $sale, ?int $activeBranchId = null): bool
    {
        $role = (string) ($user['role'] ?? '');
        $userId = (string) ($user['id'] ?? '');
        $ownBranch = isset($user['branch_id']) ? (int) $user['branch_id'] : null;
        $saleBranch = isset($sale['branch_id']) ? (int) $sale['branch_id'] : null;

        if ($role === 'super_admin') {
            return true;
        }

        switch ($role) {
            case 'branch_admin':
            case 'customer_care':
            case 'stock_manager':
                return $ownBranch !== null && $saleBranch === $ownBranch;

            case 'seller':
                return $userId !== '' && (string) ($sale['cashier_id'] ?? '') === $userId;

            case 'cashier':
                if ($userId !== '' && (string) ($sale['cashier_id'] ?? '') === $userId) {
                    return true;
                }

                // An HQ monitor watching another branch sees that branch's
                // whole sales list, so the invoices on it are theirs to open.
                $monitored = $activeBranchId ?? $ownBranch;
                $isMonitor = $ownBranch !== null
                    && $ownBranch === BranchAccess::HEAD_QUARTERS_ID
                    && $monitored !== null
                    && $monitored !== $ownBranch;

                return $isMonitor && $saleBranch === $monitored;

            default:
                return false;
        }
    }

    /**
     * Who may receive a payment against an invoice. Same branch/sale rule as
     * downloading the invoice, and a cashier monitoring another branch stays
     * read-only (no money is recorded from a monitor screen).
     */
    public static function canReceivePayment(array $user, array $sale, ?int $activeBranchId = null): bool
    {
        if (!self::canSale($user, $sale, $activeBranchId)) {
            return false;
        }

        $role = (string) ($user['role'] ?? '');

        if ($role === 'cashier') {
            $ownBranch = isset($user['branch_id']) ? (int) $user['branch_id'] : null;
            $active = $activeBranchId ?? $ownBranch;

            return $ownBranch !== null && $active === $ownBranch;
        }

        return in_array($role, ['super_admin', 'branch_admin', 'customer_care', 'stock_manager', 'seller'], true);
    }

    /**
     * Served orders only. Everyone except Super Admin is limited to their own
     * branch; Cashier, Seller, Stock Manager and Customer Care also only get
     * the order they picked (the same isolation OrderWorkflowService applies).
     */
    public static function canOrder(array $user, array $order, ?int $activeBranchId = null): bool
    {
        $role = (string) ($user['role'] ?? '');
        $userId = (string) ($user['id'] ?? '');
        $ownBranch = isset($user['branch_id']) ? (int) $user['branch_id'] : null;
        $orderBranch = isset($order['branch_id']) ? (int) $order['branch_id'] : null;

        if (($order['status'] ?? '') !== 'served') {
            return false;
        }

        if ($role === 'super_admin') {
            return true;
        }

        if ($role === 'branch_admin') {
            return $ownBranch !== null && $orderBranch === $ownBranch;
        }

        if (!in_array($role, ['cashier', 'seller', 'stock_manager', 'customer_care'], true)) {
            return false;
        }

        $branch = $activeBranchId ?? $ownBranch;
        if ($branch === null || $orderBranch !== $branch) {
            return false;
        }

        $assigned = (string) ($order['assigned_to'] ?? '');
        $cashier = (string) ($order['cashier_id'] ?? '');

        return $userId !== '' && ($assigned === $userId || $cashier === $userId);
    }
}
