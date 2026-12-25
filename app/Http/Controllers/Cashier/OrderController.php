<?php

namespace App\Http\Controllers\Cashier;

use App\Http\Controllers\Controller;
use App\Services\CashierScope;
use App\Services\BottleStockService;
use App\Services\OrderWorkflowService;
use App\Services\ProductVarietyStockService;
use App\Services\SupabaseService;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    private SupabaseService $supabase;
    private CashierScope $scope;

    private ProductVarietyStockService $varieties;

    private OrderWorkflowService $workflow;

    public function __construct()
    {
        $this->supabase = new SupabaseService();
        $this->varieties = new ProductVarietyStockService($this->supabase);
        $this->scope = new CashierScope($this->supabase);
        $this->workflow = new OrderWorkflowService($this->supabase);
    }

    /**
     * The three tabs. Pending is the shared queue anyone can claim; picked and
     * served orders are only ever shown to the cashier who picked them.
     */
    public function index(Request $request)
    {
        $branchId = $this->scope->activeBranchId();
        $userId = auth()->user()->supabase_id ?? auth()->id();

        $tab = $this->workflow->resolveTab($request->query('tab'));
        $orders = $this->workflow->tabRows($branchId, $tab, $userId, true, $request->query('q'));

        return view('cashier.orders.index', [
            'orders' => $orders,
            'counts' => $this->workflow->counts($branchId, $userId),
            'pickers' => $this->workflow->pickerNames($orders),
            'tab' => $tab,
            'tabRoute' => 'cashier.orders.index',
            'nameRoute' => 'cashier.orders.personal-name',
            'transitions' => OrderWorkflowService::TRANSITIONS,
            'userId' => $userId,
            'inCrossBranch' => $this->scope->inCrossBranchMode(),
            'activeBranchName' => $this->scope->activeBranchName(),
        ]);
    }

    public function show($orderId)
    {
        $userId = auth()->user()->supabase_id ?? auth()->id();

        $order = $this->workflow->findForShow((int) $orderId, $this->scope->activeBranchId(), $userId);

        if (!$order) {
            abort(404);
        }

        // Name the bottling the customer chose so it is packed from the right
        // size and packaging.
        foreach ($order->items ?? [] as $item) {
            $item->variety_label = $this->varietyLabel((int) ($item->volume ?? 0), (string) ($item->variant ?? ''));
        }

        return view('cashier.orders.show', [
            'order' => $order,
            'transitions' => OrderWorkflowService::TRANSITIONS,
            'userId' => $userId,
            'nameRoute' => 'cashier.orders.personal-name',
            'canName' => $this->workflow->isOwnedBy((array) $order, $userId),
            'isLoyal' => (new \App\Services\Invoices\InvoicePaymentService($this->supabase))->isLoyalCustomer($order->customer_id ?? ($order->customer->id ?? 0)),
        ]);
    }

    /**
     * Human label for the bottling a customer ordered, empty when the line is
     * a plain product.
     */
    private function varietyLabel(int $volume, string $variant): string
    {
        return $volume > 0 && $variant !== '' ? $this->varieties->pickLabel($volume, $variant) : '';
    }

    private function noteFromRequest(Request $request): array
    {
        return [
            'note' => $request->note,
            'created_by' => auth()->user()->supabase_id ?? auth()->id(),
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Claim a pending order.
     *
     * The claim itself lives in the workflow service so the compare-and-set is
     * checked: if another cashier picked this order a moment earlier the write
     * matches no row, and the cashier is told it has gone rather than being
     * shown a success that did not happen.
     */
    public function pick(Request $request, $orderId)
    {
        $request->validate(['note' => 'required|string|max:2000']);

        // The branch the cashier is currently working in, not their home
        // branch: the list they clicked "Pick" from is scoped to
        // activeBranchId(), so the write has to use the same branch or the
        // order is rejected as "not found" while it is plainly on screen.
        $result = $this->workflow->pick(
            (int) $orderId,
            (int) $this->scope->activeBranchId(),
            auth()->user()->supabase_id ?? auth()->id(),
            $request->note
        );

        if (!$result['ok']) {
            return back()->with('error', $result['message']);
        }

        return redirect()->route('cashier.orders.show', $orderId)->with('success', $result['message']);
    }

    /**
     * Save, edit or clear this cashier's personal name for the order.
     */
    public function personalName(Request $request, $orderId)
    {
        $request->validate([
            'personal_order_name' => 'nullable|string|max:' . OrderWorkflowService::LABEL_MAX,
        ]);

        $result = $this->workflow->savePersonalName(
            (int) $orderId,
            $this->scope->activeBranchId(),
            auth()->user()->supabase_id ?? auth()->id(),
            $request->personal_order_name
        );

        if (!$result['ok']) {
            return back()->with('error', $result['message'])->withInput();
        }

        return back()->with('success', $result['message']);
    }

    /**
     * Mark a picked order as served — the customer has received it.
     * Records the sale, deducts branch stock, then closes the order.
     */
    public function serve(Request $request, $orderId)
    {
        $request->validate(['note' => 'required|string|max:2000'] + \App\Services\SalePaymentService::serveRules($request->boolean('create_bill')));

        $order = $this->supabase->find('orders', $orderId);
        $supabaseUserId = auth()->user()->supabase_id ?? auth()->id();
        if (!$order || !$this->workflow->isOwnedBy($order, $supabaseUserId) || ($order['status'] ?? '') !== 'picked') {
            abort(403);
        }

        // The shared workflow records the order's one sale (idempotent), flips
        // the order to served and deducts stock once. The cashier handover no
        // longer keeps its own copy of that logic, so every role produces the
        // same sale and the same stock movements.
        $result = $this->workflow->serve(
            (int) $orderId,
            $this->scope->activeBranchId(),
            $supabaseUserId,
            (string) $request->input('note'),
            $request->input('payment_mode'),
            (array) $request->input('payments', []),
            $request->boolean('create_bill'),
            $request->boolean('partial_payment'),
            $request->input('initial_payment')
        );

        if (!$result['ok']) {
            return back()->with('error', $result['message'])->withInput();
        }

        return redirect()->route('cashier.orders.index')->with('success', $result['message']);
    }
}
