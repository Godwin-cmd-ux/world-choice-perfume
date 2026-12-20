<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureStaffSessionApi;
use App\Services\Invoices\InvoiceAccess;
use App\Services\Invoices\InvoiceService;
use App\Services\SupabaseService;
use App\Support\BranchAccess;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * Mobile twin of InvoiceController: the same PDF, the same template and the
 * same authorisation rules, reached with the app's staff-session token.
 *
 * Each role's route group sets `role` as a route default so the controller
 * knows which module asked. The user row itself always comes from the
 * server-verified session, never from anything the app sends.
 */
class InvoiceApiController extends Controller
{
    private SupabaseService $supabase;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
    }

    public function sale(Request $request, int $saleId)
    {
        $user = $this->staffUser($request);
        if (!$user) {
            abort(401, 'Your session has expired. Please sign in again.');
        }

        $sale = $this->supabase->find('sales', $saleId, 'id,branch_id,cashier_id,order_id');
        if (!$sale) {
            abort(404, 'Sale not found.');
        }

        $activeBranch = $this->activeBranch($request, $user);

        if (!InvoiceAccess::canSale($user, $sale, $activeBranch)) {
            abort(403, 'You are not allowed to download this invoice.');
        }

        $invoice = (new InvoiceService($this->supabase))->forSale($saleId);
        if (!$invoice) {
            abort(404, 'Sale not found.');
        }

        return $this->pdf($invoice);
    }

    public function order(Request $request, int $orderId)
    {
        $user = $this->staffUser($request);
        if (!$user) {
            abort(401, 'Your session has expired. Please sign in again.');
        }

        $order = $this->supabase->find('orders', $orderId, 'id,branch_id,cashier_id,assigned_to,status');
        if (!$order) {
            abort(404, 'Order not found.');
        }

        $activeBranch = $this->activeBranch($request, $user);

        if (!InvoiceAccess::canOrder($user, $order, $activeBranch)) {
            abort(403, $order['status'] !== 'served'
                ? 'An invoice is only available for served orders.'
                : 'You are not allowed to download this invoice.');
        }

        $invoice = (new InvoiceService($this->supabase))->forOrder($orderId);
        if (!$invoice) {
            abort(404, 'Order not found.');
        }

        return $this->pdf($invoice);
    }

    private function pdf(array $invoice)
    {
        $service = new InvoiceService($this->supabase);

        return Pdf::loadView('invoices.pdf', [
            'invoice' => $invoice,
            'business' => $service->business(),
            'logo' => $service->logoDataUri(),
        ])->setPaper('a4')->download($invoice['filename']);
    }

    private function staffUser(Request $request): ?array
    {
        $user = EnsureStaffSessionApi::user($request);
        if (!is_array($user)) {
            return null;
        }

        return [
            'id' => $user['id'] ?? null,
            'role' => $user['role'] ?? null,
            'branch_id' => $user['branch_id'] ?? null,
        ];
    }

    /**
     * Cashier monitor support, same rule as CaBaseController: only the HQ
     * cashier or a Super Admin may name another branch to read.
     */
    private function activeBranch(Request $request, array $user): ?int
    {
        $own = isset($user['branch_id']) ? (int) $user['branch_id'] : null;
        $requested = (int) $request->query('monitor_branch', 0);
        $role = (string) ($user['role'] ?? '');

        if ($requested > 0 && $requested !== $own) {
            $canMonitor = $role === 'super_admin'
                || ($role === 'cashier' && $own === BranchAccess::HEAD_QUARTERS_ID);

            if ($canMonitor) {
                return $requested;
            }
        }

        return $own;
    }
}
