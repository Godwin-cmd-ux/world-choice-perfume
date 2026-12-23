<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureStaffSessionApi;
use App\Services\CashierScope;
use App\Services\Invoices\InvoiceAccess;
use App\Services\Invoices\InvoicePaymentService;
use App\Services\SalePaymentService;
use App\Services\SupabaseService;
use App\Support\BranchAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * PAY INVOICE — collect one payment or a split payment against an invoice.
 *
 * The invoice is the sale row; every payment is stored in invoice_payments by
 * InvoicePaymentService. Authorisation is checked on the server: a role can
 * only pay an invoice it can already open, and a cashier monitoring another
 * branch stays read-only.
 */
class InvoicePaymentController extends Controller
{
    private SupabaseService $supabase;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
    }

    /** Payment screen for one invoice (JSON for the mobile app). */
    public function show(Request $request, $saleId)
    {
        $sale = $this->supabase->find(
            'sales',
            $saleId,
            '*, customer:customers(id,name,phone,email), cashier:users(id,name), branch:branches(id,name)'
        );

        if (!$sale) {
            abort(404, 'Invoice not found.');
        }

        $user = $this->staffUser($request);
        if (!$user) {
            abort(403, 'You are not allowed to open this invoice.');
        }

        $activeBranch = $this->activeBranchFor($request, $user);

        if (!InvoiceAccess::canSale($user, $sale, $activeBranch)) {
            abort(403, 'You are not allowed to open this invoice.');
        }

        if (!InvoiceAccess::canReceivePayment($user, $sale, $activeBranch)) {
            abort(403, 'Payments cannot be recorded from this view.');
        }

        $service = new InvoicePaymentService($this->supabase);
        $state = $service->financialState($sale);
        $idempotencyKey = (string) Str::uuid();

        if ($request->expectsJson()) {
            return response()->json([
                'sale' => $sale,
                'invoice' => $state,
                'can_pay' => $state['balance'] > 0,
                'idempotency_key' => $idempotencyKey,
            ]);
        }

        $saleObj = (object) $sale;
        if (isset($sale['customer']) && is_array($sale['customer'])) {
            $saleObj->customer = (object) $sale['customer'];
        }
        if (isset($sale['branch']) && is_array($sale['branch'])) {
            $saleObj->branch = (object) $sale['branch'];
        }

        return view('invoices.pay', [
            'sale' => $saleObj,
            'invoice' => $state,
            'payments' => $state['payments'],
            'idempotencyKey' => $idempotencyKey,
            'statusLabel' => InvoicePaymentService::statusLabel($state['payment_status']),
        ]);
    }

    /** Record one payment (single or split) against the invoice. */
    public function store(Request $request, $saleId)
    {
        $validated = $request->validate([
            'payment_mode' => 'required|in:single,multi',
            'amount' => 'required|numeric|min:0.01',
            'payments' => 'required|array|min:1',
            'payments.*.method' => 'required|' . SalePaymentService::methodRule(),
            'payments.*.amount' => 'nullable|numeric|min:0',
            'payments.*.reference' => 'nullable|string|max:255',
            'idempotency_key' => 'required|string|max:120',
            'notes' => 'nullable|string|max:500',
        ]);

        $sale = $this->supabase->find('sales', $saleId, '*');
        if (!$sale) {
            abort(404, 'Invoice not found.');
        }

        $user = $this->staffUser($request);
        if (!$user) {
            return $this->failRequest($request, 'You are not allowed to pay this invoice.');
        }

        $activeBranch = $this->activeBranchFor($request, $user);

        if (!InvoiceAccess::canSale($user, $sale, $activeBranch)) {
            return $this->failRequest($request, 'You are not allowed to pay this invoice.');
        }

        if (!InvoiceAccess::canReceivePayment($user, $sale, $activeBranch)) {
            return $this->failRequest($request, 'Payments cannot be recorded from this view.');
        }

        $service = new InvoicePaymentService($this->supabase);
        $state = $service->financialState($sale);

        if ($state['balance'] <= 0.005) {
            return $this->failRequest($request, 'This invoice is already fully paid.');
        }

        $checked = $service->validatePaymentRequest(
            (string) $validated['payment_mode'],
            $validated['amount'],
            $validated['payments'],
            $state['balance']
        );

        if (!$checked['ok']) {
            return $this->failRequest($request, $checked['error']);
        }

        $result = $service->recordPayment(
            $sale,
            $user['id'],
            $checked['lines'],
            [
                'idempotency_key' => (string) $validated['idempotency_key'],
                'source' => 'pay_invoice',
                'notes' => $validated['notes'] ?? null,
            ]
        );

        if (!$result['ok']) {
            return $this->failRequest($request, $result['message']);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $result['message'],
                'duplicate' => $result['duplicate'],
                'invoice' => $result['state'],
            ]);
        }

        return redirect()->back()->with('success', $result['message']);
    }

    private function failRequest(Request $request, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => ['payment' => [$message]],
            ], 422);
        }

        return back()->withErrors(['payment' => $message])->withInput();
    }

    /** The signed-in staff member, from web session or mobile session token. */
    private function staffUser(Request $request): ?array
    {
        $user = auth()->user();

        if ($user) {
            return [
                'id' => $user->supabase_id ?? $user->id,
                'role' => $user->role ?? null,
                'branch_id' => $user->branch_id ?? null,
            ];
        }

        $session = EnsureStaffSessionApi::user($request);
        if (!is_array($session)) {
            return null;
        }

        return [
            'id' => $session['id'] ?? null,
            'role' => $session['role'] ?? null,
            'branch_id' => $session['branch_id'] ?? null,
        ];
    }

    /** Cashier monitoring support, web session and mobile request. */
    private function activeBranchFor(Request $request, array $user): ?int
    {
        $own = isset($user['branch_id']) ? (int) $user['branch_id'] : null;
        $role = (string) ($user['role'] ?? '');

        if ($own === null) {
            return null;
        }

        if ($role === 'super_admin') {
            return $own;
        }

        if ($role !== 'cashier') {
            return $own;
        }

        $requested = (int) $request->input('monitor_branch', $request->query('monitor_branch', 0));
        if ($requested > 0 && $requested !== $own && $own === BranchAccess::HEAD_QUARTERS_ID) {
            return $requested;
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
