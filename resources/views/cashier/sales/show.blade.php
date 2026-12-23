@extends('layouts.app')
@section('title', 'Sale ' . $sale->sale_number)
@section('header', 'Sale Receipt')

@section('content')
@if(!empty($sale->id))
    <div class="mb-3 flex justify-end gap-3">
        @if(!empty($canPay))
            <a href="{{ route('invoices.sales.pay', $sale->id) }}" class="inline-flex items-center px-4 py-2 rounded-lg text-white text-sm font-medium" style="background-color:#F89A1E;">
                <i class="fas fa-money-bill-wave mr-1"></i> Pay Invoice
            </a>
        @endif
        @include('partials.invoice-link', ['saleId' => $sale->id])
    </div>
@endif
@include('cashier.partials.cross-branch-banner')
@php
    $financial = $financial ?? [
        'amount_paid' => $sale->amount_paid ?? (in_array($sale->payment_status ?? '', ['paid', 'completed'], true) ? $sale->total : 0),
        'balance' => $sale->balance ?? 0,
        'payment_status' => \App\Services\Invoices\InvoicePaymentService::normaliseStatus($sale->payment_status ?? null),
    ];
    $payments = $payments ?? [];
    $fs = $financial['payment_status'] ?? 'pending';
    $fsClass = $fs === 'paid' ? 'bg-green-100 text-green-800' : ($fs === 'partially_paid' ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800');
@endphp
<div class="max-w-lg mx-auto">
    <div class="bg-white rounded-xl shadow p-6" id="receipt">
        <div class="text-center mb-6">
            <img src="{{ asset('our_logo.jpeg') }}" class="w-16 h-16 rounded-full mx-auto mb-2 object-cover">
            <h2 class="text-xl font-bold">World Choice Perfume</h2>
            <p class="text-sm text-gray-500">{{ $sale->branch?->name }}</p>
        </div>
        <div class="border-t border-b py-3 mb-4 text-sm">
            <div class="flex justify-between"><span>Invoice #:</span><strong>{{ $sale->sale_number }}</strong></div>
            <div class="flex justify-between"><span>Type:</span><span class="px-2 py-0.5 rounded-full text-xs @if(($sale->sale_type ?? '') === 'wholesale') bg-blue-100 text-blue-800 @else bg-amber-100 text-amber-800 @endif">{{ ucfirst($sale->sale_type ?? 'retail') }}</span></div>
            <div class="flex justify-between"><span>Date:</span><span>{{ \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</span></div>
            <div class="flex justify-between"><span>Cashier:</span><span>{{ $sale->cashier->name }}</span></div>
            @if(!empty($sale->notes))
                <div class="flex justify-between"><span>Notes:</span><span>{{ $sale->notes }}</span></div>
            @endif
            <div class="flex justify-between"><span>Payment:</span><span class="text-sm">{{ $sale->payment_summary ?? str_replace('_', ' ', ucfirst($sale->payment_method ?? 'N/A')) }}</span></div>
            @if(!empty($sale->delay_reason))
                <div class="flex justify-between"><span>Delay reason:</span><span class="text-sm">{{ $sale->delay_reason }}</span></div>
            @endif
            <div class="flex justify-between"><span>Status:</span>
                <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $fsClass }}">{{ \App\Services\Invoices\InvoicePaymentService::statusLabel($fs) }}</span>
            </div>
            @if($sale->customer)
                <div class="flex justify-between"><span>Customer:</span><span>{{ $sale->customer->name }}</span></div>
                <div class="flex justify-between"><span>Phone:</span><span>{{ $sale->customer->phone }}</span></div>
            @endif
        </div>
        <table class="w-full text-sm mb-4">
            <thead><tr class="border-b"><th class="text-left py-1">Item</th><th class="text-center">Qty</th><th class="text-right">Price</th><th class="text-right">Total</th></tr></thead>
            <tbody>
                @foreach($sale->items as $item)
                    <tr class="border-b">
                        <td class="py-2">{{ $item->product->name }}@if(!empty($item->volume)) <span class="text-xs text-gray-500">({{ $item->volume }}ml · {{ str_replace('_', ' ', $item->variant ?? '') }})</span>@endif</td>
                        <td class="text-center">{{ $item->quantity }}</td>
                        <td class="text-right">TZS {{ number_format($item->unit_price) }}</td>
                        <td class="text-right font-medium">TZS {{ number_format($item->total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <div class="space-y-1 text-sm border-t pt-3">
            <div class="flex justify-between"><span class="text-gray-500">Total</span><strong>TZS {{ number_format($sale->total, 2) }}</strong></div>
            <div class="flex justify-between"><span class="text-gray-500">Amount Paid</span><span class="text-green-700 font-semibold">TZS {{ number_format((float) $financial['amount_paid'], 2) }}</span></div>
            <div class="flex justify-between"><span class="text-gray-500">Outstanding Balance</span><span class="{{ (float) $financial['balance'] > 0 ? 'text-amber-700 font-bold' : 'text-gray-500' }}">TZS {{ number_format((float) $financial['balance'], 2) }}</span></div>
        </div>

        @if(!empty($payments))
            <div class="mt-4 border-t pt-3">
                <p class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-2">Payment History</p>
                @foreach($payments as $payment)
                    <div class="flex justify-between text-xs py-1 border-b last:border-0">
                        <span class="text-gray-500">{{ \Carbon\Carbon::parse($payment['paid_at'] ?? $payment['created_at'] ?? now())->timezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }} · {{ \App\Services\SalePaymentService::methodLabel((string) ($payment['method'] ?? 'cash')) }}</span>
                        <span class="font-medium">TZS {{ number_format((float) ($payment['amount'] ?? 0), 2) }}</span>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="text-center mt-6 text-sm text-gray-400">Thank you for your purchase!</div>
    </div>
    <div class="mt-4 text-center">
        <a href="{{ route('cashier.sales.index') }}" class="text-amber-700 hover:underline"><i class="fas fa-arrow-left mr-1"></i> Back to Sales</a>
    </div>
</div>
@endsection
