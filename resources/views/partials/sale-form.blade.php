{{-- Shared sale wizard: Sale type → Customer (skippable) → Products → Payment.
     One flow for cashier, seller, customer care, branch admin and stock manager,
     so every role is asked for the same things in the same order. Saving a
     draft is offered on the Products step, where the cart already exists.

     Params: $formAction (POST target), $accent, $hasDiscount (stock manager),
     $backRoute (optional link back to the sales list), $draftRoute. --}}
@php
    $accent = $accent ?? 'amber';
    $backRoute = $backRoute ?? null;
    $draftRoute = $draftRoute ?? null;
    $steps = [1 => 'Sale type', 2 => 'Customer', 3 => 'Products', 4 => 'Payment'];
@endphp

{{-- The step rail builds its accent classes at runtime, so every role's accent
     is written out literally here for Tailwind to compile. --}}
<div class="hidden bg-amber-600 bg-amber-100 text-amber-700 bg-cyan-600 bg-cyan-100 text-cyan-700 bg-emerald-600 bg-emerald-100 text-emerald-700"></div>

@if ($backRoute)
    <a href="{{ $backRoute }}" class="inline-block text-sm text-gray-500 hover:text-gray-700 mb-4">
        <i class="fas fa-arrow-left mr-1"></i> Back to Sales
    </a>
@endif

<form method="POST" action="{{ $formAction }}" id="saleForm" class="max-w-3xl mx-auto">
    @csrf
    <input type="hidden" name="customer_id" id="customer_id" value="">
    <input type="hidden" name="sale_type" id="sale_type" value="retail">
    <input type="hidden" name="create_bill" id="create_bill" value="0">
    <input type="hidden" name="partial_payment" id="partial_payment" value="0">
    <input type="hidden" name="initial_payment" id="initial_payment" value="">
    @include('partials.sale-draft-fields', ['draft' => $draft ?? null])

    {{-- Progress rail. Later steps unlock one at a time; finished ones stay
         clickable so a wrong choice can be corrected without losing the cart. --}}
    <ol class="bg-white rounded-xl shadow p-3 sm:p-4 flex items-center gap-1.5 sm:gap-2">
        @foreach ($steps as $n => $label)
            <li class="flex-1 min-w-0">
                <button type="button" data-step-go="{{ $n }}" onclick="goToStep({{ $n }})"
                    aria-label="Step {{ $n }}: {{ $label }}" aria-current="false"
                    class="w-full flex items-center gap-2 rounded-lg px-1.5 sm:px-2 py-1.5 transition">
                    <span class="sale-step-dot flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-gray-100 text-xs font-bold text-gray-400">{{ $n }}</span>
                    <span class="sale-step-label hidden sm:block truncate text-xs font-semibold text-gray-400">{{ $label }}</span>
                </button>
            </li>
        @endforeach
    </ol>

    <!-- Step 1: Sale type -->
    <section class="sale-step mt-6" data-step="1">
        <div class="bg-white rounded-xl shadow p-6">
            <h3 class="font-semibold mb-1"><i class="fas fa-tags mr-1"></i> Sale Type</h3>
            <p class="text-xs text-gray-400 mb-4">Choose how this sale is priced. The product list follows your choice.</p>
            <div class="flex gap-2">
                <button type="button" onclick="setSaleType('retail')" id="tab-retail"
                    class="flex-1 py-2.5 rounded-lg text-sm font-semibold transition-all bg-{{ $accent }}-600 text-white shadow">
                    <i class="fas fa-store mr-1"></i> Retail
                </button>
                <button type="button" onclick="setSaleType('wholesale')" id="tab-wholesale"
                    class="flex-1 py-2.5 rounded-lg text-sm font-semibold transition-all bg-gray-100 text-gray-600 hover:bg-{{ $accent }}-100 hover:text-{{ $accent }}-700">
                    <i class="fas fa-boxes mr-1"></i> Wholesale
                </button>
            </div>
            <p id="sale-type-hint" class="text-[10px] text-gray-400 mt-2"><i class="fas fa-info-circle mr-1"></i> Custom prices allowed</p>
        </div>
        <div class="mt-4 flex justify-end">
            <button type="button" onclick="goToStep(2)" style="background-color: #F89A1E;"
                class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition">
                Continue <i class="fas fa-arrow-right ml-1"></i>
            </button>
        </div>
    </section>

    <!-- Step 2: Customer (optional) -->
    <section class="sale-step mt-6 hidden" data-step="2">
        <div class="bg-white rounded-xl shadow p-6">
            <h3 class="font-semibold mb-1"><i class="fas fa-user mr-1"></i> Customer</h3>
            <p class="text-xs text-gray-400 mb-3">Search an existing customer or add a new one — or skip for a walk-in sale.</p>

            <div class="flex items-stretch gap-2 mb-3">
                <div class="relative flex-1">
                    <input type="text" id="customerSearch" placeholder="Search by name or phone..."
                        class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $accent }}-500" autocomplete="off">
                    <div id="customerResults" class="absolute z-10 w-full bg-white border rounded-lg shadow-lg mt-1 hidden max-h-48 overflow-y-auto"></div>
                </div>
                <button type="button" id="customerSearchBtn" aria-label="Search customers" title="Search customers"
                    style="background-color: #F89A1E;"
                    class="shrink-0 inline-flex items-center justify-center px-3.5 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition">
                    <i class="fas fa-search"></i>
                </button>
            </div>

            <div id="selectedCustomer" class="hidden mb-3 p-3 bg-green-50 border border-green-200 rounded-lg">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-green-800" id="selectedCustomerName"></p>
                        <p class="text-xs text-green-600" id="selectedCustomerPhone"></p>
                    </div>
                    <button type="button" onclick="clearCustomer()" class="text-red-500 hover:text-red-700 text-xs"><i class="fas fa-times"></i></button>
                </div>
            </div>

            <div id="newCustomerForm" class="hidden space-y-2 mb-3 p-3 border border-dashed rounded-lg">
                <p class="text-xs font-semibold text-gray-600">New customer</p>
                <div id="newCustomerError" class="hidden text-xs text-red-600"></div>
                <input type="text" name="customer_name" id="newCustomerName" placeholder="Customer name" autocomplete="off"
                    oninput="document.getElementById('customer_id').value='';"
                    class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $accent }}-500">
                <input type="text" name="customer_phone" id="newCustomerPhone" placeholder="Phone number, e.g. 0682 601154" autocomplete="off"
                    oninput="document.getElementById('customer_id').value='';"
                    class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $accent }}-500">
                <button type="button" id="saveCustomerBtn" onclick="saveNewCustomer()"
                    style="background-color: #F89A1E;"
                    class="w-full px-4 py-2 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition disabled:opacity-50">
                    <i class="fas fa-save mr-1"></i> Save Customer
                </button>
            </div>

            <button type="button" onclick="toggleNewCustomer()" id="newCustomerBtn" class="w-full px-4 py-2.5 rounded-lg border border-{{ $accent }}-500 text-{{ $accent }}-700 text-sm font-semibold hover:bg-{{ $accent }}-50 transition">
                <i class="fas fa-user-plus mr-1"></i> Add Customer
            </button>
        </div>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
            <button type="button" onclick="skipCustomer()" class="text-sm text-gray-500 hover:text-gray-800 underline">
                Skip — walk-in customer
            </button>
            <div class="flex items-center gap-2 ml-auto">
                <button type="button" onclick="goToStep(1)" class="px-4 py-2.5 rounded-lg bg-gray-100 text-gray-600 text-sm font-semibold hover:bg-gray-200 transition">
                    <i class="fas fa-arrow-left mr-1"></i> Back
                </button>
                <button type="button" onclick="goToStep(3)" style="background-color: #F89A1E;"
                    class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition">
                    Continue <i class="fas fa-arrow-right ml-1"></i>
                </button>
            </div>
        </div>
    </section>

    <!-- Step 3: Products -->
    <section class="sale-step mt-6 hidden" data-step="3">
        @include('partials.sale-products-card', ['accent' => $accent])

        <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
            <button type="button" onclick="goToStep(2)" class="px-4 py-2.5 rounded-lg bg-gray-100 text-gray-600 text-sm font-semibold hover:bg-gray-200 transition">
                <i class="fas fa-arrow-left mr-1"></i> Back
            </button>
            <div class="flex flex-wrap items-center gap-2 ml-auto">
                {{-- Drafts are parked here, once the cart exists, instead of
                     waiting until the payment step. --}}
                @if($draftRoute)
                    @include('partials.sale-draft-actions', [
                        'draftRoute' => $draftRoute,
                        'accent' => $accent,
                    ])
                @endif
                <button type="button" onclick="goToStep(4)" style="background-color: #F89A1E;"
                    class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition">
                    Continue to Payment <i class="fas fa-arrow-right ml-1"></i>
                </button>
            </div>
        </div>
    </section>

    <!-- Step 4: Payment -->
    <section class="sale-step mt-6 hidden" data-step="4">
        <div class="bg-white rounded-xl shadow p-6">
            <h3 class="font-semibold mb-4"><i class="fas fa-credit-card mr-1"></i> Payment Mode</h3>

            <div class="flex items-center justify-between mb-4 pb-3 border-b">
                <span class="text-sm text-gray-500">Amount due</span>
                <span id="payment-grand-total" class="text-lg font-bold text-{{ $accent }}-700">TZS 0</span>
            </div>

            <div class="flex gap-3 mb-4">
                <label class="flex items-center gap-2 px-4 py-2 border rounded-lg cursor-pointer hover:bg-gray-50 transition payment-mode-option border-{{ $accent }}-500 bg-{{ $accent }}-50" data-mode="single">
                    <input type="radio" name="payment_mode" value="single" checked onchange="togglePaymentMode('single')">
                    <span class="text-sm font-medium">Single Payment</span>
                </label>
                <label class="flex items-center gap-2 px-4 py-2 border rounded-lg cursor-pointer hover:bg-gray-50 transition payment-mode-option" data-mode="multi">
                    <input type="radio" name="payment_mode" value="multi" onchange="togglePaymentMode('multi')">
                    <span class="text-sm font-medium">Multi Payment</span>
                </label>
            </div>

            <div id="singlePayment" class="space-y-3">
                <select name="payments[0][method]" class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $accent }}-500">
                    @foreach (\App\Services\SalePaymentService::options() as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            <div id="multiPayment" class="hidden space-y-3">
                <div id="payment-rows" class="space-y-2">
                    <div class="payment-row flex gap-2 items-center">
                        <select name="payments[0][method]" class="w-40 px-3 py-2 border rounded-lg text-sm">
                            @foreach (\App\Services\SalePaymentService::options() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        <input type="number" name="payments[0][amount]" step="0.01" min="0" placeholder="Amount" class="flex-1 px-3 py-2 border rounded-lg text-sm payment-amount" oninput="validatePayments()">
                        <button type="button" onclick="removePaymentRow(this)" class="text-red-500 hover:text-red-700 px-2"><i class="fas fa-times"></i></button>
                    </div>
                </div>
                <button type="button" onclick="addPaymentRow()" class="text-{{ $accent }}-700 hover:underline text-sm"><i class="fas fa-plus mr-1"></i> Add Payment</button>
                <div class="flex justify-between items-center pt-2 border-t">
                    <span class="text-sm text-gray-500">Payment Total:</span>
                    <span id="payment-total" class="font-bold text-sm">TZS 0</span>
                </div>
                <p id="payment-mismatch" class="hidden text-xs text-red-500"><i class="fas fa-exclamation-triangle mr-1"></i> Payment total must match the amount being paid.</p>
            </div>

            {{-- PARTIAL PAYMENT — Loyal Customer only. The single/multi payment
                 controls above collect the initial amount entered here. --}}
            <div id="partialPaymentPanel" class="hidden mt-4 p-4 rounded-lg border-2 border-blue-300 bg-blue-50 space-y-3">
                <div class="flex items-center gap-2 text-blue-800 font-semibold text-sm"><i class="fas fa-hand-holding-usd"></i> Partial Payment</div>
                <div>
                    <label for="initialPaymentAmount" class="block text-xs font-semibold text-gray-600 mb-1">Amount paying now (TZS)</label>
                    <input type="number" id="initialPaymentAmount" step="0.01" min="0.01" placeholder="e.g. 200000" class="w-full px-3 py-2 border rounded-lg text-sm" oninput="partialRefresh()">
                </div>
                <div class="flex justify-between text-sm">
                    <span class="text-gray-600">Invoice total</span>
                    <span id="partialTotal" class="font-semibold">TZS 0</span>
                </div>
                <div class="flex justify-between text-sm">
                    <span class="text-gray-600">Outstanding balance</span>
                    <span id="partialBalance" class="font-bold text-blue-800">TZS 0</span>
                </div>
                <p class="text-xs text-gray-500">Use the payment method (or split methods) above for the amount paying now.</p>
                <p id="partialError" class="hidden text-xs text-red-600"></p>
                <button type="button" onclick="submitPartialPayment()" class="w-full px-5 py-2.5 rounded-lg bg-blue-600 text-white text-sm font-semibold hover:bg-blue-700 transition">
                    <i class="fas fa-check-circle mr-1"></i> Confirm Partial Payment
                </button>
            </div>

            <div class="mt-5 pt-4 border-t space-y-3">
                <div>
                    <label for="saleDate" class="block text-sm font-medium text-gray-700 mb-1">Sale date</label>
                    <input type="date" id="saleDate" name="sale_date" max="{{ \App\Support\BusinessDay::now()->toDateString() }}"
                        value="{{ old('sale_date', \App\Support\BusinessDay::now()->toDateString()) }}"
                        onchange="toggleDelayReason()"
                        class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $accent }}-500 @error('sale_date') border-red-500 @enderror">
                    <p class="text-xs text-gray-400 mt-1">Select a past date to record a sale for an earlier day. Leave today's date for a normal sale.</p>
                    @error('sale_date') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
                @php
                    $saleDateDefault = \App\Support\BusinessDay::now()->toDateString();
                    $saleDateValue = old('sale_date', $saleDateDefault);
                    $delayReasonShown = old('delay_reason') || ($saleDateValue !== '' && $saleDateValue !== $saleDateDefault);
                @endphp
                <div id="delayReasonWrap" class="{{ $delayReasonShown ? '' : 'hidden' }}">
                    <label for="delayReason" class="block text-sm font-medium text-gray-700 mb-1">Reason for delay</label>
                    <input type="text" id="delayReason" name="delay_reason" maxlength="500" value="{{ old('delay_reason') }}"
                        placeholder="Why was this sale recorded late?"
                        class="w-full px-3 py-2 border rounded-lg text-sm focus:ring-2 focus:ring-{{ $accent }}-500 @error('delay_reason') border-red-500 @enderror">
                    <p class="text-xs text-gray-400 mt-1">Required when the sale date is not today.</p>
                    @error('delay_reason') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>
            </div>
        </div>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-2">
            <button type="button" onclick="goToStep(3)" class="px-4 py-2.5 rounded-lg bg-gray-100 text-gray-600 text-sm font-semibold hover:bg-gray-200 transition">
                <i class="fas fa-arrow-left mr-1"></i> Back
            </button>
            <div class="flex flex-wrap items-center gap-2 ml-auto">
                {{-- CREATE BILL is offered only when the selected customer is a
                     Loyal Customer (the server re-checks the classification).
                     It completes the sale with a PENDING invoice, no payment. --}}
                <button type="button" id="createBillBtn" class="hidden px-5 py-2.5 rounded-lg border-2 border-amber-600 text-amber-700 text-sm font-semibold hover:bg-amber-50 transition" onclick="submitCreditBill()">
                    <i class="fas fa-file-invoice mr-1"></i> Create Bill
                </button>
                <button type="button" id="partialPaymentBtn" class="hidden px-5 py-2.5 rounded-lg border-2 border-blue-600 text-blue-700 text-sm font-semibold hover:bg-blue-50 transition" onclick="openPartialPayment()">
                    <i class="fas fa-hand-holding-usd mr-1"></i> Partial Payment
                </button>
                <button type="submit" style="background-color: #F89A1E;" class="px-6 py-2.5 rounded-lg text-white text-sm font-semibold hover:opacity-90 transition" id="submitBtn" onclick="preparePaidSale()">
                    <i class="fas fa-check-circle mr-1"></i> Complete Sale
                </button>
            </div>
        </div>
        <p id="createBillHint" class="hidden mt-2 text-xs text-amber-700"><i class="fas fa-star mr-1"></i> Loyal Customer — you can create a credit bill or accept a partial payment.</p>
    </section>
</form>

@push('scripts')
@include('partials.sale-script', ['accent' => $accent, 'hasDiscount' => $hasDiscount ?? false])
<script>
function toggleDelayReason() {
    var date = document.getElementById('saleDate');
    var wrap = document.getElementById('delayReasonWrap');
    var reason = document.getElementById('delayReason');
    if (!date || !wrap || !reason) return;
    var past = date.value !== '' && date.value !== date.max;
    wrap.classList.toggle('hidden', !past);
    if (!past) reason.value = '';
}
document.addEventListener('DOMContentLoaded', toggleDelayReason);
</script>
@endpush
