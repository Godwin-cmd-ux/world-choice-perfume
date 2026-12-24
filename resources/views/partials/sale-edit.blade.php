@extends($layout ?? 'layouts.app')
@section('title', 'Edit Sale')
@section('header', 'Edit Sale')

@section('content')
@php
    $items = is_array($sale->items ?? null) ? $sale->items : [];
    $isBill = (bool) ($isBill ?? false);
@endphp
<div class="max-w-3xl">
    <div class="bg-white rounded-xl shadow p-6">
        <div class="mb-5 border-b pb-4">
            <p class="text-sm text-gray-500">Sale <span class="font-semibold text-gray-800">{{ $sale->sale_number }}</span></p>
            <p class="text-xs text-gray-400 mt-1">
                Completed {{ \Carbon\Carbon::parse($sale->created_at)->setTimezone(\App\Support\BusinessDay::TIMEZONE)->format('M d, Y H:i') }}.
                Only sales completed today can be corrected. Reducing a quantity returns the goods — including empty bottles — to stock; increasing it takes more out.
            </p>        </div>

        <form method="POST" action="{{ route($routes['update'], $sale->id) }}" id="sale-edit-form">
            @csrf
            @method('PUT')

            <div class="space-y-4">
                @if(!empty($items))
                    <div>
                        <h2 class="text-sm font-semibold text-gray-700 mb-2">Sale lines</h2>
                        @error('items') <p class="text-red-500 text-xs mb-2">{{ $message }}</p> @enderror
                        <div class="overflow-x-auto border rounded-lg">
                            <table class="w-full text-sm">
                                <thead class="bg-gray-50 text-xs text-gray-500">
                                    <tr>
                                        <th class="text-left px-3 py-2">Item</th>
                                        <th class="text-center px-3 py-2">Quantity</th>
                                        <th class="text-right px-3 py-2">Unit price</th>
                                        <th class="text-right px-3 py-2">Line total</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($items as $index => $item)
                                        @php
                                            $lineName = (string) ($item['product']['name'] ?? ('Product #' . ($item['product_id'] ?? '?')));
                                            $volume = (int) ($item['volume'] ?? 0);
                                            $variant = trim((string) ($item['variant'] ?? ''));
                                            if ($volume > 0) {
                                                $lineName .= ' — ' . $volume . 'ml' . ($variant !== '' ? ' (' . $variant . ')' : '');
                                            } elseif (preg_match('/^Empty Bottle\s+(\d+)\s*ml$/i', $lineName, $matches)) {
                                                $lineName .= ' — ' . $matches[1] . 'ml';
                                            }
                                            $unitPrice = (float) ($item['unit_price'] ?? 0);
                                            $oldQuantity = old("items.{$index}.quantity", $item['quantity'] ?? 1);
                                        @endphp
                                        <tr class="border-t">
                                            <td class="px-3 py-2">
                                                <input type="hidden" name="items[{{ $index }}][id]" value="{{ $item['id'] ?? '' }}">
                                                {{ $lineName }}
                                            </td>
                                            <td class="px-3 py-2 text-center">
                                                <input type="number" min="1" step="1"
                                                       data-sale-qty
                                                       data-unit-price="{{ $unitPrice }}"
                                                       name="items[{{ $index }}][quantity]"
                                                       value="{{ $oldQuantity }}"
                                                       class="w-20 px-2 py-1 border rounded-lg text-center @error("items.{$index}.quantity") border-red-500 @enderror">
                                                @error("items.{$index}.quantity") <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                                            </td>
                                            <td class="px-3 py-2 text-right text-gray-500">{{ number_format($unitPrice, 2) }}</td>
                                            <td class="px-3 py-2 text-right" data-line-total>{{ number_format($unitPrice * (int) $oldQuantity, 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif

                <div>
                    <label for="sale-customer" class="block text-sm font-medium text-gray-700 mb-1">Customer</label>
                    <select id="sale-customer" name="customer_id" class="w-full px-3 py-2 border rounded-lg focus:ring-2 focus:ring-amber-500 @error('customer_id') border-red-500 @enderror">
                        <option value="">Walk-in / unchanged</option>
                        @foreach($customers as $customer)
                            <option value="{{ $customer->id }}" {{ (string) old('customer_id', $sale->customer_id ?? '') === (string) $customer->id ? 'selected' : '' }}>
                                {{ $customer->name }}@if(!empty($customer->phone)) · {{ $customer->phone }}@endif
                            </option>
                        @endforeach
                    </select>
                    @error('customer_id') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                @if($isBill)
                    <div class="rounded-lg bg-amber-50 border border-amber-200 px-4 py-3">
                        <p class="text-sm font-semibold text-amber-800">Credit bill — not paid yet</p>
                        <p class="text-xs text-amber-700 mt-1">
                            This bill was given to a Loyal Customer. Saving changes keeps it unpaid and sets the amount owed to the new total.
                            Take the money through <span class="font-semibold">Pay invoice</span> when the customer pays.
                        </p>
                    </div>
                @else
                <div>
                    <label for="sale-payment-method" class="block text-sm font-medium text-gray-700 mb-1">Payment method *</label>                    @php
                        $methodOptions = \App\Services\SalePaymentService::options();
                        $currentMethod = (string) old('payment_method', $sale->payment_method ?? 'cash');
                        // An old sale may carry a retired key (bank_transfer / mobile_payment); keep it selectable when editing that sale.
                        if ($currentMethod !== '' && !array_key_exists($currentMethod, $methodOptions)) {
                            $methodOptions[$currentMethod] = \App\Services\SalePaymentService::methodLabel($currentMethod);
                        }
                    @endphp
                    <select id="sale-payment-method" name="payment_method" required class="w-full px-3 py-2 border rounded-lg focus:ring-2 focus:ring-amber-500 @error('payment_method') border-red-500 @enderror">
                        @foreach($methodOptions as $value => $label)
                            <option value="{{ $value }}" {{ $currentMethod === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('payment_method') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="sale-payment-summary" class="block text-sm font-medium text-gray-700 mb-1">Payment summary</label>
                    <input id="sale-payment-summary" type="text" name="payment_summary" maxlength="500"
                           value="{{ old('payment_summary', $sale->payment_summary ?? '') }}"
                           class="w-full px-3 py-2 border rounded-lg focus:ring-2 focus:ring-amber-500 @error('payment_summary') border-red-500 @enderror"
                           placeholder="Leave blank to rebuild from the method and total">
                    @error('payment_summary') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                @endif

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="sale-subtotal" class="block text-sm font-medium text-gray-700 mb-1">Sale amount (TZS)</label>
                        <input type="hidden" id="sale-subtotal" name="subtotal" value="{{ old('subtotal', $itemSubtotal) }}">
                        <p id="sale-subtotal-display" class="px-3 py-2 border rounded-lg bg-gray-50 font-semibold text-gray-800">TZS {{ number_format($itemSubtotal, 2) }}</p>
                        <p class="text-xs text-gray-400 mt-1">Calculated from the sale lines above.</p>
                        @error('subtotal') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="sale-discount" class="block text-sm font-medium text-gray-700 mb-1">Discount (TZS)</label>
                        <input id="sale-discount" type="number" step="0.01" min="0" name="discount"
                               value="{{ old('discount', $sale->discount ?? 0) }}"
                               class="w-full px-3 py-2 border rounded-lg focus:ring-2 focus:ring-amber-500 @error('discount') border-red-500 @enderror">
                        @error('discount') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div>
                    <label for="sale-notes" class="block text-sm font-medium text-gray-700 mb-1">Notes</label>
                    <textarea id="sale-notes" name="notes" rows="3" maxlength="2000"
                              class="w-full px-3 py-2 border rounded-lg focus:ring-2 focus:ring-amber-500 @error('notes') border-red-500 @enderror"
                              placeholder="Reason for the correction">{{ old('notes', $sale->notes ?? '') }}</textarea>
                    @error('notes') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
            </div>

            <div class="flex flex-wrap gap-3 mt-6">
                <a href="{{ route($routes['index']) }}" class="px-4 py-2 border rounded-lg text-gray-600 hover:bg-gray-50">Cancel</a>
                <button type="submit" style="background-color: #F89A1E;" class="px-6 py-2 hover:opacity-90 text-white rounded-lg font-medium">
                    <i class="fas fa-save mr-1"></i> Update Sale
                </button>
            </div>
        </form>
    </div>
</div>

@if(!empty($items))
<script>
(function () {
    const form = document.getElementById('sale-edit-form');
    if (!form) return;

    const subtotalInput = document.getElementById('sale-subtotal');
    const subtotalDisplay = document.getElementById('sale-subtotal-display');

    function recalculate() {
        let subtotal = 0;
        form.querySelectorAll('[data-sale-qty]').forEach(function (input) {
            const quantity = Math.max(0, parseInt(input.value, 10) || 0);
            const price = parseFloat(input.dataset.unitPrice || 0);
            const lineTotal = quantity * price;
            subtotal += lineTotal;
            const cell = input.closest('tr').querySelector('[data-line-total]');
            if (cell) cell.textContent = lineTotal.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
        });
        subtotalInput.value = subtotal.toFixed(2);
        subtotalDisplay.textContent = 'TZS ' + subtotal.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});
    }

    form.querySelectorAll('[data-sale-qty]').forEach(function (input) {
        input.addEventListener('input', recalculate);
    });
})();
</script>
@endif
@endsection
