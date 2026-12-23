@extends('layouts.app')
@section('title', 'Pay Invoice ' . $sale->sale_number)
@section('header', 'Pay Invoice')

@section('content')
@php
    $accent = 'amber';
    $paidSoFar = (float) $invoice['amount_paid'];
    $balance = (float) $invoice['balance'];
    $total = (float) $invoice['total'];
    $badgeClass = $invoice['payment_status'] === 'paid'
        ? 'bg-green-100 text-green-800'
        : ($invoice['payment_status'] === 'partially_paid' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800');
@endphp

<div class="max-w-2xl mx-auto">
    <div class="bg-white rounded-xl shadow p-6 mb-4">
        <div class="flex items-start justify-between gap-3 border-b pb-4 mb-4">
            <div>
                <p class="text-xs uppercase tracking-wide text-gray-400">Invoice</p>
                <h2 class="text-xl font-bold">{{ $sale->sale_number }}</h2>
                <p class="text-sm text-gray-500">{{ $sale->customer->name ?? 'Walk-in Customer' }}@if(!empty($sale->customer->phone)) · {{ $sale->customer->phone }}@endif</p>
            </div>
            <span class="px-2.5 py-1 rounded-full text-xs font-semibold {{ $badgeClass }}">{{ $statusLabel }}</span>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-sm">
            <div class="p-3 rounded-lg bg-gray-50">
                <p class="text-xs text-gray-400">Original Invoice</p>
                <p class="font-bold">TZS {{ number_format($total, 2) }}</p>
            </div>
            <div class="p-3 rounded-lg bg-gray-50">
                <p class="text-xs text-gray-400">Previously Paid</p>
                <p class="font-bold text-green-700">TZS {{ number_format($paidSoFar, 2) }}</p>
            </div>
            <div class="p-3 rounded-lg bg-amber-50">
                <p class="text-xs text-amber-600">Outstanding Balance</p>
                <p class="font-bold text-amber-800">TZS {{ number_format($balance, 2) }}</p>
            </div>
        </div>
    </div>

    @if($errors->any())
        <div class="mb-4 p-3 rounded-lg bg-red-50 border border-red-200 text-sm text-red-700">
            @foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach
        </div>
    @endif

    @if($balance <= 0.005)
        <div class="bg-white rounded-xl shadow p-6 text-center">
            <p class="text-green-700 font-semibold mb-2"><i class="fas fa-check-circle mr-1"></i> This invoice is fully paid.</p>
            <a href="{{ url()->previous() }}" class="text-amber-700 hover:underline text-sm">Go back</a>
        </div>
    @else
        <form method="POST" action="{{ route('invoices.sales.pay.store', $sale->id) }}" class="bg-white rounded-xl shadow p-6" id="payInvoiceForm">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', $idempotencyKey) }}">

            <div class="flex gap-3 mb-4">
                <label class="flex items-center gap-2 px-4 py-2 border rounded-lg cursor-pointer hover:bg-gray-50 transition payment-mode-option border-amber-500 bg-amber-50" data-mode="single">
                    <input type="radio" name="payment_mode" value="single" @checked(old('payment_mode', 'single') === 'single') onchange="payToggleMode('single')">
                    <span class="text-sm font-medium">Single Payment</span>
                </label>
                <label class="flex items-center gap-2 px-4 py-2 border rounded-lg cursor-pointer hover:bg-gray-50 transition payment-mode-option" data-mode="multi">
                    <input type="radio" name="payment_mode" value="multi" @checked(old('payment_mode') === 'multi') onchange="payToggleMode('multi')">
                    <span class="text-sm font-medium">Multiple Payment</span>
                </label>
            </div>

            <div class="mb-4">
                <label class="block text-xs font-semibold text-gray-500 mb-1">Amount Paying (TZS)</label>
                <input type="number" name="amount" id="payAmount" step="0.01" min="0.01" max="{{ $balance }}" required
                       value="{{ old('amount', $balance) }}" class="w-full px-3 py-2 border rounded-lg text-sm">
                <p class="text-xs text-gray-400 mt-1">Partial payments are allowed. The balance cannot go below zero.</p>
            </div>

            <div id="paySingle" class="space-y-3">
                <div>
                    <label class="block text-xs font-semibold text-gray-500 mb-1">Payment Method</label>
                    <select name="payments[0][method]" class="w-full px-3 py-2 border rounded-lg text-sm">
                        <option value="cash" @selected(old('payments.0.method', 'cash') === 'cash')>Cash</option>
                        <option value="crdb" @selected(old('payments.0.method') === 'crdb')>CRDB</option>
                        <option value="nmb" @selected(old('payments.0.method') === 'nmb')>NMB</option>
                        <option value="mpesa" @selected(old('payments.0.method') === 'mpesa')>M-PESA</option>
                        <option value="mix_by_yas" @selected(old('payments.0.method') === 'mix_by_yas')>MIX BY YAS</option>
                        <option value="bank_transfer" @selected(old('payments.0.method') === 'bank_transfer')>Bank Transfer</option>
                        <option value="mobile_payment" @selected(old('payments.0.method') === 'mobile_payment')>Mobile Payment</option>
                    </select>
                </div>
            </div>

            <div id="payMulti" class="hidden space-y-3">
                <p class="text-xs text-gray-400">Split the payment across methods. The rows must add up to the amount paying.</p>
                <div id="payRows" class="space-y-2">
                    <div class="pay-row flex flex-wrap gap-2 items-center">
                        <select name="payments[0][method]" class="w-40 px-3 py-2 border rounded-lg text-sm">
                            <option value="cash">Cash</option>
                            <option value="crdb">CRDB</option>
                            <option value="nmb">NMB</option>
                            <option value="mpesa">M-PESA</option>
                            <option value="mix_by_yas">MIX BY YAS</option>
                            <option value="bank_transfer">Bank Transfer</option>
                            <option value="mobile_payment">Mobile Payment</option>
                        </select>
                        <input type="number" name="payments[0][amount]" step="0.01" min="0" placeholder="Amount" class="pay-row-amount flex-1 px-3 py-2 border rounded-lg text-sm" oninput="payRefresh()">
                        <input type="text" name="payments[0][reference]" placeholder="Reference (optional)" class="flex-1 px-3 py-2 border rounded-lg text-sm">
                        <button type="button" onclick="payRemoveRow(this)" aria-label="Remove payment row" class="text-red-500 hover:text-red-700 px-2"><i class="fas fa-times"></i></button>
                    </div>
                </div>
                <button type="button" onclick="payAddRow()" class="text-amber-700 hover:underline text-sm"><i class="fas fa-plus mr-1"></i> Add Payment</button>
                <div class="flex justify-between items-center pt-2 border-t">
                    <span class="text-sm text-gray-500">Payment Total:</span>
                    <span id="payRowTotal" class="font-bold text-sm">TZS 0</span>
                </div>
                <p id="payMismatch" class="hidden text-xs text-red-500"><i class="fas fa-exclamation-triangle mr-1"></i> Payment rows must equal the amount paying.</p>
            </div>

            <div class="mt-4">
                <label class="block text-xs font-semibold text-gray-500 mb-1">Notes (optional)</label>
                <input type="text" name="notes" value="{{ old('notes') }}" maxlength="500" class="w-full px-3 py-2 border rounded-lg text-sm">
            </div>

            <div class="mt-5 flex items-center justify-between gap-2">
                <a href="{{ url()->previous() }}" class="text-sm text-gray-500 hover:underline">Cancel</a>
                <button type="submit" class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition" style="background-color:#F89A1E;">
                    <i class="fas fa-money-bill-wave mr-1"></i> Record Payment
                </button>
            </div>
        </form>
    @endif

    @if(!empty($payments))
        <div class="bg-white rounded-xl shadow p-6 mt-4">
            <h3 class="font-semibold mb-3"><i class="fas fa-history mr-1"></i> Payment History</h3>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-gray-50"><tr>
                        <th class="text-left py-2 px-3">Date</th>
                        <th class="text-left px-3">Method</th>
                        <th class="text-left px-3">Reference</th>
                        <th class="text-left px-3">Status</th>
                        <th class="text-right px-3">Amount</th>
                    </tr></thead>
                    <tbody>
                        @foreach($payments as $payment)
                            <tr class="border-t">
                                <td class="py-2 px-3 text-gray-500">{{ \Carbon\Carbon::parse($payment['paid_at'] ?? $payment['created_at'] ?? now())->timezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</td>
                                <td class="px-3">{{ \App\Services\SalePaymentService::methodLabel((string) ($payment['method'] ?? 'cash')) }}</td>
                                <td class="px-3 text-gray-500">{{ $payment['reference'] ?? '—' }}</td>
                                <td class="px-3 text-xs uppercase">{{ $payment['status'] ?? 'confirmed' }}</td>
                                <td class="px-3 text-right font-medium">TZS {{ number_format((float) ($payment['amount'] ?? 0), 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

@push('scripts')
<script>
function payToggleMode(mode) {
    document.querySelectorAll('.payment-mode-option').forEach(function (el) {
        el.classList.toggle('border-amber-500', el.dataset.mode === mode);
        el.classList.toggle('bg-amber-50', el.dataset.mode === mode);
    });
    var single = document.getElementById('paySingle');
    var multi = document.getElementById('payMulti');
    if (!single || !multi) return;
    single.classList.toggle('hidden', mode !== 'single');
    multi.classList.toggle('hidden', mode !== 'multi');
    single.querySelectorAll('select, input').forEach(function (el) { el.disabled = mode !== 'single'; });
    multi.querySelectorAll('select, input, button').forEach(function (el) { el.disabled = mode !== 'multi'; });
    payRefresh();
}
function payRefresh() {
    var multi = document.getElementById('payMulti');
    if (!multi || multi.classList.contains('hidden')) return;
    var amount = parseFloat(document.getElementById('payAmount')?.value || '0');
    var sum = 0;
    document.querySelectorAll('.pay-row-amount').forEach(function (input) { sum += parseFloat(input.value || '0'); });
    var out = document.getElementById('payRowTotal');
    if (out) out.textContent = 'TZS ' + sum.toLocaleString('en-US');
    var warn = document.getElementById('payMismatch');
    if (warn) warn.classList.toggle('hidden', Math.abs(sum - amount) <= 0.01);
}
function payAddRow() {
    var rows = document.getElementById('payRows');
    var first = rows.querySelector('.pay-row');
    var index = rows.querySelectorAll('.pay-row').length;
    var clone = first.cloneNode(true);
    clone.querySelectorAll('select, input').forEach(function (el) {
        if (el.name) el.name = el.name.replace(/payments\[\d+\]/, 'payments[' + index + ']');
        if (el.classList.contains('pay-row-amount') || el.name.includes('[reference]')) el.value = '';
    });
    rows.appendChild(clone);
    payRefresh();
}
function payRemoveRow(btn) {
    var rows = document.getElementById('payRows');
    if (rows.querySelectorAll('.pay-row').length > 1) {
        btn.closest('.pay-row').remove();
        payRefresh();
    }
}
document.addEventListener('DOMContentLoaded', function () {
    var amount = document.getElementById('payAmount');
    if (amount) amount.addEventListener('input', payRefresh);
    payToggleMode(document.querySelector('input[name="payment_mode"]:checked')?.value || 'single');
});
document.getElementById('payInvoiceForm')?.addEventListener('submit', function (e) {
    var mode = document.querySelector('input[name="payment_mode"]:checked')?.value || 'single';
    if (mode === 'multi') {
        var amount = parseFloat(document.getElementById('payAmount')?.value || '0');
        var sum = 0;
        document.querySelectorAll('.pay-row-amount').forEach(function (input) { sum += parseFloat(input.value || '0'); });
        if (Math.abs(sum - amount) > 0.01) {
            e.preventDefault();
            alert('Payment rows (' + sum.toLocaleString('en-US') + ') must equal the amount paying (' + amount.toLocaleString('en-US') + ').');
        }
    }
});
</script>
@endpush
@endsection
