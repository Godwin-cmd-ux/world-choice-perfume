@extends('layouts.app')
@section('title', 'Sales')
@section('header', 'Sales')

@section('header-actions')
<a href="{{ route('customer-care.sales.create') }}"
   class="inline-flex items-center gap-2 px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white rounded-lg text-sm font-medium transition">
    <i class="fas fa-plus"></i> New Sale
</a>
@include('partials.sale-drafts-panel', [
    'drafts' => $drafts ?? [],
    'draftCreateRoute' => 'customer-care.sales.create',
    'draftDeleteRoute' => 'customer-care.sales.draft.destroy',
    'accent' => 'amber',
])
@endsection

@section('content')
@php
    $statusTabs = ['all' => 'All Sales', 'paid' => 'Completed Sales', 'pending' => 'Billed Sales', 'partially_paid' => 'Partially Paid Sales'];
    $statusBadge = function ($status) {
        return match ($status) {
            'paid' => 'bg-green-100 text-green-800',
            'partially_paid' => 'bg-blue-100 text-blue-800',
            default => 'bg-amber-100 text-amber-800',
        };
    };
@endphp
<div class="bg-white rounded-xl shadow p-4 mb-6">
    <div class="flex items-center justify-between flex-wrap gap-3">
        <p class="text-sm text-gray-500">Total Revenue: <strong class="text-lg text-green-600">TZS {{ number_format($totalRevenue) }}</strong></p>
    </div>
    <form method="GET" class="flex flex-wrap items-end gap-3 mt-4">
        <div>
            <label for="cc-date-from" class="block text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">From</label>
            <input type="date" id="cc-date-from" name="date_from" value="{{ request('date_from') }}" class="px-3 py-2 border rounded-lg text-sm">
        </div>
        <div>
            <label for="cc-date-to" class="block text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">To</label>
            <input type="date" id="cc-date-to" name="date_to" value="{{ request('date_to') }}" class="px-3 py-2 border rounded-lg text-sm">
        </div>
        <div>
            <label for="cc-sale-search" class="block text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">Search</label>
            <input type="text" id="cc-sale-search" name="q" value="{{ $search ?? '' }}" placeholder="Invoice #, customer name or phone" class="px-3 py-2 border rounded-lg text-sm w-60">
        </div>
        <input type="hidden" name="payment_status" value="{{ $statusFilter ?? 'all' }}">
        <button type="submit" class="px-4 py-2 rounded-lg bg-amber-700 text-white text-sm"><i class="fas fa-filter mr-1"></i> Filter</button>
    </form>
    <div class="flex flex-wrap items-center gap-2 mt-3 border-t pt-3">
        <span class="text-xs text-gray-400">Sales category:</span>
        @foreach($statusTabs as $key => $label)
            <a href="{{ route('customer-care.sales.index', array_filter(['date_from' => request('date_from'), 'date_to' => request('date_to'), 'payment_status' => $key, 'q' => ($search ?? '') ?: null], fn ($v) => $v !== null && $v !== '')) }}"
               class="{{ ($statusFilter ?? 'all') === $key ? 'px-2.5 py-1 rounded-lg text-xs font-semibold bg-gray-800 text-white' : 'px-2.5 py-1 rounded-lg text-xs font-medium text-gray-600 hover:bg-gray-100 border border-gray-200' }}"><span class="inline-block w-2 h-2 rounded-full {{ \App\Services\Invoices\InvoicePaymentService::statusDotClass($key) }} mr-1.5 align-middle"></span><span class="align-middle">{{ $label }}</span></a>
        @endforeach
    </div>
</div>

@include('partials.sales-colour-key')

<div class="bg-white rounded-xl shadow overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50"><tr>
                <th class="text-left py-3 px-4">Invoice #</th>
                <th class="text-left px-4">Customer</th>
                <th class="text-left px-4">Cashier</th>
                <th class="text-left px-4">Items Bought</th>
                <th class="text-right px-4">Total</th>
                <th class="text-right px-4">Paid</th>
                <th class="text-right px-4">Balance</th>
                <th class="text-left px-4">Status</th>
                <th class="text-left px-4">Branch</th>
                <th class="text-left px-4">Date</th>
                <th class="text-center px-4">Action</th>
            </tr></thead>
            <tbody>
                @forelse($sales as $sale)
                    <tr class="border-t {{ \App\Services\Invoices\InvoicePaymentService::statusRowClass($sale->payment_status_normalised ?? 'pending') }}">
                        <td class="py-3 px-4 font-medium">{{ $sale->sale_number }}</td>
                        <td class="px-4 text-gray-700 font-medium">{{ $sale->customer?->name ?? '—' }}@include('partials.loyal-crown', ['loyal' => !empty($sale->customer_id) && in_array((int) $sale->customer_id, $loyalIds, true)])</td>
                        <td class="px-4 text-gray-500">{{ $sale->cashier?->name ?? '—' }}</td>
                        <td class="px-4">
                            @php
                                $names = collect($sale->items ?? [])->pluck('product.name')->filter()->values();
                                $shown = $names->take(3)->implode(', ');
                                $extra = $names->count() - 3;
                            @endphp
                            @if($shown)
                                {{ $shown }}@if($extra > 0)<span class="text-xs text-gray-400"> +{{ $extra }} more</span>@endif
                            @else
                                <span class="text-gray-300">—</span>
                            @endif
                        </td>
                        <td class="px-4 text-right font-medium text-green-600">TZS {{ number_format($sale->total) }}</td>
                        <td class="px-4 text-right text-gray-700">TZS {{ number_format($sale->amount_paid ?? 0) }}</td>
                        <td class="px-4 text-right {{ ($sale->balance ?? 0) > 0 ? 'font-semibold text-amber-700' : 'text-gray-400' }}">TZS {{ number_format($sale->balance ?? 0) }}</td>
                        <td class="px-4">
                            <span class="px-2 py-1 rounded-full text-xs font-semibold {{ $statusBadge($sale->payment_status_normalised ?? 'pending') }}">
                                {{ \App\Services\Invoices\InvoicePaymentService::statusLabel($sale->payment_status_normalised ?? 'pending') }}
                            </span>
                        </td>
                        <td class="px-4 text-gray-500">{{ $sale->branch?->name ?? '—' }}</td>
                        <td class="px-4 text-gray-500">{{ \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</td>
                        <td class="px-4 text-center">
                            <div class="inline-flex items-center justify-center gap-3">
                                <a href="{{ route('customer-care.sales.show', $sale->id) }}" class="text-blue-600 hover:underline" title="View sale"><i class="fas fa-eye"></i></a>
                                @include('partials.invoice-link', ['saleId' => $sale->id, 'compact' => true])
                                @if(($sale->balance ?? 0) > 0.005)
                                    <a href="{{ route('invoices.sales.pay', $sale->id) }}" class="text-amber-700 hover:underline text-xs font-semibold" title="Pay Invoice"><i class="fas fa-money-bill-wave mr-1"></i>Pay</a>
                                @endif
                                @include('partials.sale-change-actions', [
                                    'sale' => $sale,
                                    'editRoute' => 'customer-care.sales.edit',
                                    'destroyRoute' => 'customer-care.sales.destroy',
                                ])
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="py-8 text-center text-gray-400">No sales recorded</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
