@extends('layouts.app')
@section('title', 'Sale ' . $sale->sale_number)
@section('header', 'Sale: ' . $sale->sale_number)

@section('content')
@if(!empty($sale->id))
    <div class="mb-3 flex justify-end">
        @include('partials.invoice-link', ['saleId' => $sale->id])
    </div>
@endif
<div class="max-w-2xl mx-auto">
    <div class="bg-white rounded-xl shadow p-6">
        <div class="text-center mb-4">
            <img src="{{ asset('our_logo.jpeg') }}" class="w-16 h-16 rounded-full mx-auto mb-2 object-cover">
            <h2 class="text-xl font-bold">World Choice Perfume</h2>
            <p class="text-sm text-gray-500">{{ $sale->branch->name ?? 'Unknown branch' }}</p>
            @if($sale->is_website)
                <span class="inline-flex items-center gap-1 mt-2 px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                    <i class="fas fa-globe"></i> From Website
                </span>
            @endif
        </div>
        <div class="border-t border-b py-3 mb-4 text-sm space-y-1">
            <div class="flex justify-between"><span>Sale #:</span><strong>{{ $sale->sale_number }}</strong></div>
            <div class="flex justify-between"><span>Type:</span><span class="px-2 py-0.5 rounded-full text-xs @if(($sale->sale_type ?? '') === 'wholesale') bg-blue-100 text-blue-800 @else bg-amber-100 text-amber-800 @endif">{{ ucfirst($sale->sale_type ?? 'retail') }}</span></div>
            <div class="flex justify-between"><span>Date:</span><span>{{ \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</span></div>
            <div class="flex justify-between"><span>Branch:</span><span>{{ $sale->branch->name ?? 'Unknown' }}</span></div>
            <div class="flex justify-between"><span>Cashier:</span><span>{{ $sale->cashier->name ?? '—' }}</span></div>
            @if(!empty($sale->notes))
                <div class="flex justify-between"><span>Notes:</span><span>{{ $sale->notes }}</span></div>
            @endif
            <div class="flex justify-between"><span>Payment:</span><span class="text-sm">{{ $sale->payment_summary ?? str_replace('_', ' ', ucfirst($sale->payment_method ?? 'N/A')) }}</span></div>
            @if(!empty($sale->delay_reason))
                <div class="flex justify-between"><span>Delay reason:</span><span class="text-sm">{{ $sale->delay_reason }}</span></div>
            @endif
            <div class="flex justify-between"><span>Customer:</span><span>{{ $sale->customer->name ?? 'Walk-in' }}</span></div>
            @if(!empty($sale->customer->phone))<div class="flex justify-between"><span>Phone:</span><span>{{ $sale->customer->phone }}</span></div>@endif
        </div>
        <table class="w-full text-sm mb-4">
            <thead><tr class="border-b"><th class="text-left py-1">Item</th><th class="text-center">Qty</th><th class="text-right">Price</th><th class="text-right">Total</th></tr></thead>
            <tbody>
                @foreach($sale->items ?? [] as $item)
                    <tr class="border-b"><td class="py-2">{{ $item->product->name ?? 'Product' }}@if(!empty($item->volume)) <span class="text-xs text-gray-500">({{ $item->volume }}ml · {{ str_replace('_', ' ', $item->variant ?? '') }})</span>@endif</td><td class="text-center">{{ $item->quantity }}</td><td class="text-right">TZS {{ number_format($item->unit_price) }}</td><td class="text-right font-medium">TZS {{ number_format($item->total) }}</td></tr>
                @endforeach
            </tbody>
        </table>
        <div class="text-right text-lg font-bold text-amber-700">Total: TZS {{ number_format($sale->total) }}</div>
    </div>
    <a href="{{ route('super-admin.sales.index') }}" class="mt-4 inline-block text-amber-700 hover:underline">&larr; Back to Sales</a>
</div>
@endsection
