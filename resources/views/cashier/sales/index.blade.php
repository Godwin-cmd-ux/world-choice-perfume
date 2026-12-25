@extends('layouts.app')
@section('title', 'My Sales')
@section('header', 'My Sales')
@section('header-actions')
    @unless($inCrossBranch)
        <a href="{{ route('cashier.sales.create') }}" style="background-color: #F89A1E;" class="hover:opacity-90 text-white px-4 py-2 rounded-lg text-sm font-medium"><i class="fas fa-plus mr-1"></i> New Sale</a>
    @endunless
@include('partials.sale-drafts-panel', [
    'drafts' => $drafts ?? [],
    'draftCreateRoute' => 'cashier.sales.create',
    'draftDeleteRoute' => 'cashier.sales.draft.destroy',
    'accent' => 'amber',
])
@endsection

@section('content')
@include('cashier.partials.cross-branch-banner')

@php
    $presetClass = fn($active) => $active
        ? 'px-2.5 py-1 rounded-lg text-xs font-medium bg-amber-50 text-amber-700 border border-amber-200'
        : 'px-2.5 py-1 rounded-lg text-xs font-medium text-gray-600 hover:bg-gray-100 border border-gray-200';
    $statusTabs = ['all' => 'All Sales', 'paid' => 'Completed Sales', 'pending' => 'Billed Sales', 'partially_paid' => 'Partially Paid Sales'];
    $rangeParams = array_filter([
        'date_from' => $filterFrom ?: null,
        'date_to' => $filterTo ?: null,
        'all' => ($showAll && !$filterFrom && !$filterTo) ? 1 : null,
    ], fn ($v) => $v !== null);
    $statusBadge = function ($status) {
        return match ($status) {
            'paid' => 'bg-green-100 text-green-800',
            'partially_paid' => 'bg-blue-100 text-blue-800',
            default => 'bg-amber-100 text-amber-800',
        };
    };
@endphp
<div class="bg-white rounded-xl shadow p-4 mb-6">
    <p class="text-sm text-gray-500">Total Sales <span class="text-xs text-gray-400">({{ $rangeLabel }})</span>: <strong class="text-lg text-green-700">TZS {{ number_format($totalSales) }}</strong></p>
    <form method="GET" class="flex gap-3 items-end flex-wrap mt-4">
        <div>
            <label for="sale-date-from" class="block text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">From</label>
            <input type="date" id="sale-date-from" name="date_from" value="{{ $filterFrom }}" class="px-3 py-2 border rounded-lg text-sm">
        </div>
        <div>
            <label for="sale-date-to" class="block text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">To</label>
            <input type="date" id="sale-date-to" name="date_to" value="{{ $filterTo }}" class="px-3 py-2 border rounded-lg text-sm">
        </div>
        <div>
            <label for="sale-search" class="block text-[11px] font-semibold uppercase tracking-wide text-gray-500 mb-1">Search</label>
            <input type="text" id="sale-search" name="q" value="{{ $search ?? '' }}" placeholder="Invoice #, customer name or phone" class="px-3 py-2 border rounded-lg text-sm w-60">
        </div>
        <input type="hidden" name="payment_status" value="{{ $statusFilter ?? 'all' }}">
        <button type="submit" style="background-color: #F89A1E;" class="text-white px-4 py-2 rounded-lg text-sm"><i class="fas fa-filter mr-1"></i> Filter</button>
        @if(!$showAll && ($dateFrom !== $presets['today'] || $dateTo !== $presets['today']))
            <a href="{{ route('cashier.sales.index') }}" class="text-gray-500 text-sm px-3 py-2">Reset</a>
        @endif
    </form>
    <p class="text-xs text-gray-400 mt-2">Pick one date to see every sale on that day, or pick both for a range.</p>
    <div class="flex flex-wrap items-center gap-2 mt-3">
        <span class="text-xs text-gray-400">Quick ranges:</span>
        <a href="{{ route('cashier.sales.index') }}" class="{{ $presetClass(!$showAll && $dateFrom === $presets['today'] && $dateTo === $presets['today']) }}">Today</a>
        <a href="{{ route('cashier.sales.index', ['date_from' => $presets['last7'], 'date_to' => $presets['today']]) }}" class="{{ $presetClass(!$showAll && $dateFrom === $presets['last7'] && $dateTo === $presets['today']) }}">Last 7 days</a>
        <a href="{{ route('cashier.sales.index', ['date_from' => $presets['month'], 'date_to' => $presets['today']]) }}" class="{{ $presetClass(!$showAll && $dateFrom === $presets['month'] && $dateTo === $presets['today']) }}">This month</a>
        <a href="{{ route('cashier.sales.index', ['all' => 1]) }}" class="{{ $presetClass($showAll) }}">All dates</a>
    </div>
    <div class="flex flex-wrap items-center gap-2 mt-3 border-t pt-3">
        <span class="text-xs text-gray-400">Sales category:</span>
        @foreach($statusTabs as $key => $label)
            <a href="{{ route('cashier.sales.index', array_merge($rangeParams, ['payment_status' => $key, 'q' => ($search ?? '') ?: null])) }}"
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
                @if($inCrossBranch ?? false)
                    <th class="text-left px-4">Branch</th>
                @endif
                <th class="text-left px-4">Payment</th>
                <th class="text-right px-4">Total</th>
                <th class="text-right px-4">Paid</th>
                <th class="text-right px-4">Balance</th>
                <th class="text-left px-4">Status</th>
                <th class="text-left px-4">Date</th>
                <th class="text-center px-4">Action</th>
            </tr></thead>
            <tbody>
                @forelse($sales as $sale)
                    <tr class="border-t {{ \App\Services\Invoices\InvoicePaymentService::statusRowClass($sale->payment_status_normalised ?? 'pending') }}">
                        <td class="py-3 px-4 font-medium">{{ $sale->sale_number }}</td>
                        <td class="px-4 text-gray-500">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
                        @if($inCrossBranch ?? false)
                            <td class="px-4 text-gray-500">{{ $sale->branch?->name ?? ($activeBranchName ?? '—') }}</td>
                        @endif
                        <td class="px-4 text-xs text-gray-600">{{ $sale->payment_summary ?? $sale->payment_method ?? 'N/A' }}</td>
                        <td class="px-4 text-right font-bold text-green-700">TZS {{ number_format($sale->total) }}</td>
                        <td class="px-4 text-right text-gray-700">TZS {{ number_format($sale->amount_paid ?? 0) }}</td>
                        <td class="px-4 text-right {{ ($sale->balance ?? 0) > 0 ? 'font-semibold text-amber-700' : 'text-gray-400' }}">TZS {{ number_format($sale->balance ?? 0) }}</td>
                        <td class="px-4">
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $statusBadge($sale->payment_status_normalised ?? 'pending') }}">
                                {{ \App\Services\Invoices\InvoicePaymentService::statusLabel($sale->payment_status_normalised ?? 'pending') }}
                            </span>
                        </td>
                        <td class="px-4 text-gray-500">{{ \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</td>
                        <td class="px-4 text-center">
                            <div class="inline-flex items-center justify-center gap-3">
                                <a href="{{ route('cashier.sales.show', $sale->id) }}" class="text-blue-600 hover:underline" title="View sale"><i class="fas fa-eye"></i></a>
                                @include('partials.invoice-link', ['saleId' => $sale->id, 'compact' => true])
                                @if(($sale->balance ?? 0) > 0.005 && !($inCrossBranch ?? false))
                                    <a href="{{ route('invoices.sales.pay', $sale->id) }}" class="text-amber-700 hover:underline text-xs font-semibold" title="Pay Invoice"><i class="fas fa-money-bill-wave mr-1"></i>Pay</a>
                                @endif
                                @include('partials.sale-change-actions', [
                                    'sale' => $sale,
                                    'editRoute' => 'cashier.sales.edit',
                                    'destroyRoute' => 'cashier.sales.destroy',
                                ])
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ ($inCrossBranch ?? false) ? 10 : 9 }}" class="py-8 text-center text-gray-400">No sales for {{ strtolower($rangeLabel) }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
