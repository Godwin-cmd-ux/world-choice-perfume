{{-- Shared order-serve payment block. Same single / split payment options as
     the sale checkout (partials/sale-form.blade.php): one method, or several
     methods whose amounts must add up to the amount being paid. Loyal
     Customers can also pay partially or serve on credit (Create Bill).
     The server checks every rule through OrderWorkflowService before serving.

     Params: $total (amount due), $accent (tailwind colour key), $isLoyal (bool). --}}
@php
    $opAccent = $accent ?? 'amber';
    $opTotal = (float) ($total ?? 0);
    $opLoyal = !empty($isLoyal);
@endphp

<div class="order-payment mt-4 border-t pt-3" data-total="{{ $opTotal }}" data-next-row="1" data-is-loyal="{{ $opLoyal ? '1' : '0' }}" data-type="full">
    <h3 class="font-semibold mb-1"><i class="fas fa-credit-card mr-1"></i> Payment Method</h3>
    <p class="text-xs text-gray-400 mb-3">Collect the payment before serving this order — the same single or split payment rules as a sale.</p>

    <input type="hidden" name="create_bill" class="op-create-bill" value="0">
    <input type="hidden" name="partial_payment" class="op-partial-flag" value="0">
    <input type="hidden" name="initial_payment" class="op-initial-hidden" value="">

    <div class="flex items-center justify-between mb-3 pb-2 border-b">
        <span class="text-sm text-gray-500">Amount due</span>
        <span class="text-base font-bold">TZS {{ number_format($opTotal) }}</span>
    </div>

    @if($opLoyal)
        <div class="flex flex-wrap gap-2 mb-3">
            <button type="button" class="op-type-btn px-3 py-2 rounded-lg border text-sm font-medium border-{{ $opAccent }}-500 bg-{{ $opAccent }}-50" data-type="full" onclick="opSelectType(this, 'full')">Full Payment</button>
            <button type="button" class="op-type-btn px-3 py-2 rounded-lg border text-sm font-medium border-gray-200" data-type="partial" onclick="opSelectType(this, 'partial')">Partial Payment</button>
            <button type="button" class="op-type-btn px-3 py-2 rounded-lg border text-sm font-medium border-gray-200" data-type="bill" onclick="opSelectType(this, 'bill')">Create Bill</button>
        </div>
    @endif

    <div class="op-payment-block">
        <div class="flex gap-2 mb-3">
            <label class="flex items-center gap-2 px-3 py-2 border rounded-lg cursor-pointer hover:bg-gray-50 transition">
                <input type="radio" name="payment_mode" value="single" checked onchange="opSelectMode(this)">
                <span class="text-sm font-medium">Single Payment</span>
            </label>
            <label class="flex items-center gap-2 px-3 py-2 border rounded-lg cursor-pointer hover:bg-gray-50 transition">
                <input type="radio" name="payment_mode" value="multi" onchange="opSelectMode(this)">
                <span class="text-sm font-medium">Multi Payment</span>
            </label>
        </div>

        <div class="op-single">
            <select name="payments[0][method]" aria-label="Payment method" class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $opAccent }}-500">
                @foreach (\App\Services\SalePaymentService::options() as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </div>

        <div class="op-multi hidden space-y-2">
            <div class="op-rows space-y-2">
                <div class="op-row flex gap-2 items-center">
                    <select name="payments[0][method]" aria-label="Payment method" class="w-40 px-3 py-2 border rounded-lg text-sm">
                        @foreach (\App\Services\SalePaymentService::options() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <input type="number" name="payments[0][amount]" step="0.01" min="0" placeholder="Amount" aria-label="Amount" class="op-amount flex-1 px-3 py-2 border rounded-lg text-sm" oninput="opRefresh(this.closest('.order-payment'))">
                    <button type="button" onclick="opRemoveRow(this)" aria-label="Remove payment row" class="text-red-500 hover:text-red-700 px-2"><i class="fas fa-times"></i></button>
                </div>
            </div>
            <button type="button" onclick="opAddRow(this)" class="text-{{ $opAccent }}-700 hover:underline text-sm"><i class="fas fa-plus mr-1"></i> Add Payment</button>
            <div class="flex justify-between items-center pt-2 border-t">
                <span class="text-sm text-gray-500">Payment Total:</span>
                <span class="op-total font-bold text-sm">TZS 0</span>
            </div>
            <p class="op-mismatch hidden text-xs text-red-500"><i class="fas fa-exclamation-triangle mr-1"></i> Payment total must match the amount being paid.</p>
        </div>
    </div>

    @if($opLoyal)
        <div class="op-initial hidden mt-3 p-3 rounded-lg border-2 border-blue-300 bg-blue-50 space-y-2">
            <label class="block text-xs font-semibold text-gray-600">Amount paying now (TZS)</label>
            <input type="number" step="0.01" min="0.01" placeholder="e.g. 200000" class="op-initial-input w-full px-3 py-2 border rounded-lg text-sm" oninput="opRefresh(this.closest('.order-payment'))">
            <div class="flex justify-between text-sm">
                <span class="text-gray-600">Outstanding balance</span>
                <span class="op-balance font-bold text-blue-800">TZS {{ number_format($opTotal) }}</span>
            </div>
            <p class="text-xs text-gray-500">The single/split payment controls above apply to the amount paying now.</p>
        </div>
        <div class="op-bill-note hidden mt-3 p-3 rounded-lg border-2 border-amber-300 bg-amber-50 text-sm text-amber-800">
            <i class="fas fa-file-invoice mr-1"></i> Loyal Customer — this order is served on credit. The full amount (TZS {{ number_format($opTotal) }}) stays outstanding on the invoice.
        </div>
    @endif
</div>

@once
@push('scripts')
<script>
// Order-serve payment block — the same behaviour as the sale checkout payment step.
function opSelectType(btn, type) {
    var root = btn.closest('.order-payment');
    if (!root) return;
    if ((type === 'partial' || type === 'bill') && root.dataset.isLoyal !== '1') return;
    root.dataset.type = type;
    root.querySelectorAll('.op-type-btn').forEach(function (b) {
        var active = b.dataset.type === type;
        b.classList.toggle('border-gray-200', !active);
        b.classList.toggle('bg-gray-100', active);
        b.classList.toggle('font-semibold', active);
    });
    var block = root.querySelector('.op-payment-block');
    var initial = root.querySelector('.op-initial');
    var billNote = root.querySelector('.op-bill-note');
    if (block) block.classList.toggle('hidden', type === 'bill');
    if (initial) initial.classList.toggle('hidden', type !== 'partial');
    if (billNote) billNote.classList.toggle('hidden', type !== 'bill');

    var createBill = root.querySelector('.op-create-bill');
    var partialFlag = root.querySelector('.op-partial-flag');
    if (createBill) createBill.value = type === 'bill' ? '1' : '0';
    if (partialFlag) partialFlag.value = type === 'partial' ? '1' : '0';
    if (type !== 'partial') {
        var hidden = root.querySelector('.op-initial-hidden');
        if (hidden) hidden.value = '';
    }

    if (block) {
        block.querySelectorAll('select, input').forEach(function (el) { el.disabled = type === 'bill'; });
    }

    var mode = root.querySelector('input[name="payment_mode"]:checked');
    if (type === 'bill' && mode) {
        // A bill collects no payment; the payment controls are not posted.
        root.querySelectorAll('.op-payment-block select, .op-payment-block input').forEach(function (el) { el.disabled = true; });
    } else if (mode) {
        opSelectMode(mode);
    }
    opRefresh(root);
}
function opSelectMode(radio) {
    var root = radio.closest('.order-payment');
    var mode = radio.value;
    var single = root.querySelector('.op-single');
    var multi = root.querySelector('.op-multi');
    single.classList.toggle('hidden', mode !== 'single');
    multi.classList.toggle('hidden', mode !== 'multi');
    single.querySelectorAll('select, input').forEach(function (el) { el.disabled = mode !== 'single'; });
    multi.querySelectorAll('select, input, button').forEach(function (el) { el.disabled = mode !== 'multi'; });
    opRefresh(root);
}
function opTarget(root) {
    var total = parseFloat(root.dataset.total || '0');
    if (root.dataset.type === 'partial') {
        var input = root.querySelector('.op-initial-input');
        return input ? parseFloat(input.value || '0') : 0;
    }
    return total;
}
function opRefresh(root) {
    if (!root) return;
    var total = parseFloat(root.dataset.total || '0');
    if (root.dataset.type === 'partial') {
        var initialInput = root.querySelector('.op-initial-input');
        var initialVal = initialInput ? parseFloat(initialInput.value || '0') : 0;
        var hidden = root.querySelector('.op-initial-hidden');
        if (hidden) hidden.value = initialVal > 0 ? String(initialVal) : '';
        var balEl = root.querySelector('.op-balance');
        if (balEl) balEl.textContent = 'TZS ' + Math.max(0, total - initialVal).toLocaleString('en-US');
    }
    var mode = root.querySelector('input[name="payment_mode"]:checked');
    if (!mode || mode.value !== 'multi') return;
    var target = opTarget(root);
    var sum = 0;
    root.querySelectorAll('.op-amount').forEach(function (input) { sum += parseFloat(input.value || '0'); });
    var label = 'TZS ' + sum.toLocaleString('en-US');
    var out = root.querySelector('.op-total');
    if (out) out.textContent = label;
    var mismatch = Math.abs(sum - target) > 0.01;
    var warn = root.querySelector('.op-mismatch');
    if (warn) warn.classList.toggle('hidden', !mismatch);
}
function opAddRow(btn) {
    var root = btn.closest('.order-payment');
    var rows = root.querySelector('.op-rows');
    var first = rows.querySelector('.op-row');
    var index = parseInt(root.dataset.nextRow || '1', 10);
    var clone = first.cloneNode(true);
    clone.querySelectorAll('select, input').forEach(function (el) {
        if (el.name) el.name = el.name.replace(/payments\[\d+\]/, 'payments[' + index + ']');
        if (el.classList.contains('op-amount')) el.value = '';
    });
    rows.appendChild(clone);
    root.dataset.nextRow = String(index + 1);
    opRefresh(root);
}
function opRemoveRow(btn) {
    var root = btn.closest('.order-payment');
    var rows = root.querySelector('.op-rows');
    if (rows.querySelectorAll('.op-row').length > 1) {
        btn.closest('.op-row').remove();
        opRefresh(root);
    }
}
function opValidateForm(form) {
    var root = form.querySelector('.order-payment');
    if (!root) return true;
    var type = root.dataset.type || 'full';
    if (type === 'bill') return true;

    var total = parseFloat(root.dataset.total || '0');
    var mode = root.querySelector('input[name="payment_mode"]:checked');
    var modeVal = mode ? mode.value : 'single';
    var target = total;

    if (type === 'partial') {
        var initialInput = root.querySelector('.op-initial-input');
        var initial = initialInput ? parseFloat(initialInput.value || '0') : 0;
        if (!(initial > 0)) { alert('Enter an initial payment greater than zero.'); return false; }
        if (initial >= total) { alert('The initial payment must be less than the order total. Use Full Payment instead.'); return false; }
        target = initial;
        var hidden = root.querySelector('.op-initial-hidden');
        if (hidden) hidden.value = String(initial);
    }

    if (!modeVal) { alert('Choose a payment method before serving the order.'); return false; }
    if (modeVal === 'single') {
        var select = root.querySelector('.op-single select');
        if (!select || !select.value) { alert('Choose a payment method before serving the order.'); return false; }
        return true;
    }

    var sum = 0;
    root.querySelectorAll('.op-amount').forEach(function (input) { sum += parseFloat(input.value || '0'); });
    if (Math.abs(sum - target) > 0.01) {
        alert('Payment total (' + sum.toLocaleString('en-US') + ') must equal the amount being paid (' + target.toLocaleString('en-US') + ').');
        return false;
    }
    return true;
}
</script>
@endpush
@endonce
