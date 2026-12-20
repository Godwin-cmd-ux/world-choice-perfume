<?php

namespace App\Http\Controllers;

use App\Services\CashierScope;
use App\Services\Invoices\InvoiceAccess;
use App\Services\Invoices\InvoiceService;
use App\Services\SupabaseService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

/**
 * "Download Invoice" for every eligible sale and served order.
 *
 * One controller, one PDF template, one authorisation check for every role.
 * The PDF is generated from stored rows only; this controller never writes.
 */
class InvoiceController extends Controller
{
    private SupabaseService $supabase;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
    }

    /** Invoice for a sale row. */
    public function sale(Request $request, $saleId)
    {
        $sale = $this->supabase->find('sales', $saleId, 'id,branch_id,cashier_id,order_id');
        if (!$sale) {
            abort(404);
        }

        $user = $this->staffUser();
        if (!$user) {
            abort(403);
        }

        $activeBranch = $this->activeBranchFor($request, $user);

        if (!InvoiceAccess::canSale($user, $sale, $activeBranch)) {
            abort(403, 'You are not allowed to download this invoice.');
        }

        $invoice = (new InvoiceService($this->supabase))->forSale((int) $saleId);
        if (!$invoice) {
            abort(404);
        }

        return $this->pdfResponse($invoice);
    }

    /** Invoice for a served order (same document as its linked sale). */
    public function order(Request $request, $orderId)
    {
        $order = $this->supabase->find('orders', $orderId, 'id,branch_id,cashier_id,assigned_to,status');
        if (!$order) {
            abort(404);
        }

        $user = $this->staffUser();
        if (!$user) {
            abort(403);
        }

        $activeBranch = $this->activeBranchFor($request, $user);

        if (!InvoiceAccess::canOrder($user, $order, $activeBranch)) {
            abort(403, 'You are not allowed to download this invoice.');
        }

        $invoice = (new InvoiceService($this->supabase))->forOrder((int) $orderId);
        if (!$invoice) {
            abort(404);
        }

        return $this->pdfResponse($invoice);
    }

    /**
     * Public customer invoice, reachable only through a short-lived signed
     * link shown on the customer's own tracked-order result. No staff session
     * is involved, and only served orders exist to the customer.
     */
    public function customerOrder(Request $request, $orderId)
    {
        $order = $this->supabase->find('orders', $orderId, 'id,status');
        if (!$order || ($order['status'] ?? '') !== 'served') {
            abort(404);
        }

        $invoice = (new InvoiceService($this->supabase))->forOrder((int) $orderId);
        if (!$invoice) {
            abort(404);
        }

        return $this->pdfResponse($invoice);
    }

    private function pdfResponse(array $invoice)
    {
        $service = new InvoiceService($this->supabase);

        $pdf = Pdf::loadView('invoices.pdf', [
            'invoice' => $invoice,
            'business' => $service->business(),
            'logo' => $service->logoDataUri(),
        ])->setPaper('a4');

        return $pdf->download($invoice['filename']);
    }

    /** Resolve the signed-in staff member to the shape InvoiceAccess expects. */
    private function staffUser(): ?array
    {
        $user = auth()->user();
        if (!$user) {
            return null;
        }

        return [
            'id' => $user->supabase_id ?? $user->id,
            'role' => $user->role ?? null,
            'branch_id' => $user->branch_id ?? null,
        ];
    }

    /** The monitored branch while an HQ cashier watches another branch. */
    private function activeBranchFor(Request $request, array $user): ?int
    {
        $own = isset($user['branch_id']) ? (int) $user['branch_id'] : null;

        if ($own === null) {
            return null;
        }

        if (($user['role'] ?? '') === 'super_admin') {
            return $own;
        }

        if (($user['role'] ?? '') !== 'cashier') {
            return $own;
        }

        try {
            $scope = new CashierScope($this->supabase);
            if ($scope->inCrossBranchMode()) {
                return $scope->activeBranchId();
            }
        } catch (\Throwable $e) {
            // Fall back to the member's own branch.
        }

        return $own;
    }
}
