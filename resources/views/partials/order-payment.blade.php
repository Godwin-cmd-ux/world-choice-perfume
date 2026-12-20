{{-- Shared order-serve payment block. Same single / split payment options as
     the sale checkout (partials/sale-form.blade.php): one method, or several
     methods whose amounts must add up to the order total. The server checks
     the very same rules through SalePaymentService before serving the order.

     Params: $total (amount due), $accent (tailwind colour key). --}}
@php
    $opAccent = $accent ?? 'amber';
    $opTotal = (float) ($total ?? 0);
@endphp

<div class="order-payment mt-4 border-t pt-3" data-total="{{ $opTotal }}" data-next-row="1">
    <h3 class="font-semibold mb-1"><i class="fas fa-credit-card mr-1"></i> Payment Method</h3>
    <p class="text-xs text-gray-400 mb-3">Collect the payment before serving this order — the same single or split payment rules as a sale.</p>

    <div class="flex items-center justify-between mb-3 pb-2 border-b">
        <span class="text-sm text-gray-500">Amount due</span>
        <span class="text-base font-bold">TZS {{ number_format($opTotal) }}</span>
    </div>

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
            <option value="cash">Cash</option>
            <option value="bank_transfer">Bank Transfer</option>
            <option value="mobile_payment">Mobile Payment</option>
        </select>
    </div>

    <div class="op-multi hidden space-y-2">
        <div class="op-rows space-y-2">
            <div class="op-row flex gap-2 items-center">
                <select name="payments[0][method]" aria-label="Payment method" class="w-40 px-3 py-2 border rounded-lg text-sm">
                    <option value="cash">Cash</option>
                    <option value="bank_transfer">Bank Transfer</option>
                    <option value="mobile_payment">Mobile Payment</option>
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
        <p class="op-mismatch hidden text-xs text-red-500"><i class="fas fa-exclamation-triangle mr-1"></i> Payment total must equal the order total.</p>
    </div>
</div>

@once
@push('scripts')
<script>
// Order-serve payment block — the same behaviour as the sale checkout payment step.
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
function opRefresh(root) {
    if (!root) return;
    var mode = root.querySelector('input[name="payment_mode"]:checked');
    if (!mode || mode.value !== 'multi') return;
    var total = parseFloat(root.dataset.total || '0');
    var sum = 0;
    root.querySelectorAll('.op-amount').forEach(function (input) { sum += parseFloat(input.value || '0'); });
    var label = 'TZS ' + sum.toLocaleString('en-US');
    var out = root.querySelector('.op-total');
    if (out) out.textContent = label;
    var mismatch = Math.abs(sum - total) > 0.01;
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
    var checked = root.querySelector('input[name="payment_mode"]:checked');
    var mode = checked ? checked.value : 'single';
    if (mode === 'single') {
        var select = root.querySelector('.op-single select');
        if (!select || !select.value) { alert('Choose a payment method before serving the order.'); return false; }
        return true;
    }
    var total = parseFloat(root.dataset.total || '0');
    var sum = 0;
    root.querySelectorAll('.op-amount').forEach(function (input) { sum += parseFloat(input.value || '0'); });
    if (Math.abs(sum - total) > 0.01) {
        alert('Payment total (' + sum.toLocaleString('en-US') + ') must equal the order total (' + total.toLocaleString('en-US') + ').');
        return false;
    }
    return true;
}
</script>
@endpush
@endonce
