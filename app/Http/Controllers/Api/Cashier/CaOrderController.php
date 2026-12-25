<?php

namespace App\Http\Controllers\Api\Cashier;

use App\Services\OrderWorkflowService;
use Illuminate\Http\Request;

/**
 * JSON twin of the cashier Orders screens. The tabs run ISOLATED, the same
 * way the website's cashier controller calls the workflow: pending is the
 * shared branch queue anyone may claim, and picked/served orders are only
 * listed for the cashier who claimed them.
 *
 * Two routes differ from the other staff roles, exactly as on the website:
 * pick and serve are dedicated endpoints that each REQUIRE a note, and
 * serve is not the workflow's plain close — it is the full handover: the
 * order is closed, the sale is recorded, branch stock (and the exact
 * bottling buckets) are deducted and the movements are written, ending in
 * the website's "order_served" audit.
 *
 * While an HQ monitor watches another branch every write is refused — the
 * website's readonly middleware does it there, assertNotMonitoring() here.
 */
class CaOrderController extends CaBaseController
{
    private function workflow(): OrderWorkflowService
    {
        return new OrderWorkflowService($this->supabase);
    }

    public function index(Request $request)
    {
        $workflow = $this->workflow();
        $branchId = $this->activeBranchId($request);
        $userId = $this->performingUserId($request);

        $tab = $workflow->resolveTab($request->query('tab'));
        $orders = $workflow->tabRows($branchId, $tab, $userId, true, $request->query('q'));

        return response()->json([
            'orders' => collect($orders)->map(fn ($o) => (array) $o)->values()->all(),
            'counts' => $workflow->counts($branchId, $userId, true),
            'pickers' => $workflow->pickerNames($orders),
            'tab' => $tab,
            'tabLabels' => OrderWorkflowService::TAB_LABELS,
            'transitions' => OrderWorkflowService::TRANSITIONS,
            'userId' => $userId,
            'scope' => $this->scopePayload($request),
        ]);
    }

    public function show(Request $request, int $orderId)
    {
        $workflow = $this->workflow();
        $userId = $this->performingUserId($request);
        $order = $workflow->findForShow($orderId, $this->activeBranchId($request), $userId, true);

        if (! $order) {
            abort(404, 'Order not found.');
        }

        // Name the bottling the customer chose so it is packed from the
        // right size and packaging (the website decorates the same way).
        $varieties = $this->varieties();
        foreach ($order->items ?? [] as $item) {
            $item->variety_label = ((int) ($item->volume ?? 0)) > 0 && (string) ($item->variant ?? '') !== ''
                ? $varieties->pickLabel((int) $item->volume, (string) $item->variant)
                : '';
        }

        return response()->json([
            'order' => (array) $order,
            'transitions' => OrderWorkflowService::TRANSITIONS,
            'userId' => $userId,
            'canName' => $workflow->isOwnedBy((array) $order, $userId),
            'scope' => $this->scopePayload($request),
        ]);
    }

    /**
     * Claim a pending order. The note is required (the website validates
     * the very same rule before calling the workflow), and the compare-and-
     * set inside the workflow means the loser of a race is told the order
     * has gone rather than shown a success that did not happen.
     */
    public function pick(Request $request, int $orderId)
    {
        $this->assertNotMonitoring($request);
        $request->validate(['note' => 'required|string|max:2000']);

        $result = $this->workflow()->pick(
            $orderId,
            $this->activeBranchId($request),
            $this->performingUserId($request),
            (string) $request->input('note')
        );

        if (! $result['ok']) {
            $this->fail(['error' => $result['message']]);
        }

        return response()->json(['message' => $result['message']]);
    }

    /**
     * Mark a picked order as served — the customer has received it.
     * Records the sale, deducts branch stock, then closes the order.
     * Ported from the website's Cashier\OrderController::serve.
     */
    public function serve(Request $request, int $orderId)
    {
        $this->assertNotMonitoring($request);
        $request->validate(['note' => 'required|string|max:2000'] + \App\Services\SalePaymentService::serveRules($request->boolean('create_bill')));

        $order = $this->supabase->find('orders', $orderId);
        $supabaseUserId = $this->performingUserId($request);
        if (! $order || ! $this->workflow()->isOwnedBy($order, $supabaseUserId) || ($order['status'] ?? '') !== 'picked') {
            abort(403, 'Only the cashier who picked this order can serve it.');
        }

        // Shared workflow: one idempotent sale, one stock deduction, same audit.
        $result = $this->workflow()->serve(
            $orderId,
            $this->activeBranchId($request),
            $supabaseUserId,
            (string) $request->input('note'),
            $request->input('payment_mode'),
            (array) $request->input('payments', []),
            $request->boolean('create_bill'),
            $request->boolean('partial_payment'),
            $request->input('initial_payment')
        );

        if (! $result['ok']) {
            $this->fail(['error' => $result['message']]);
        }

        return response()->json(['message' => $result['message']]);
    }
    /** Save, edit or clear this cashier's personal name for the order. */
    public function personalName(Request $request, int $orderId)
    {
        $this->assertNotMonitoring($request);
        $request->validate([
            'personal_order_name' => 'nullable|string|max:'.OrderWorkflowService::LABEL_MAX,
        ]);

        $result = $this->workflow()->savePersonalName(
            $orderId,
            $this->activeBranchId($request),
            $this->performingUserId($request),
            $request->input('personal_order_name')
        );

        if (! $result['ok']) {
            $this->fail(['error' => $result['message']]);
        }

        return response()->json(['message' => $result['message']]);
    }
}
