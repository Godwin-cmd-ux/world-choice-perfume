@extends('layouts.app')
@section('title', 'Sales History')
@section('header', 'Sales History')
@section('header-actions')
    <a href="{{ route('branch-admin.sales.create') }}" style="background-color: #F89A1E;" class="hover:opacity-90 text-white px-4 py-2 rounded-lg text-sm font-medium"><i class="fas fa-plus mr-1"></i> New Sale</a>
@include('partials.sale-drafts-panel', [
    'drafts' => $drafts ?? [],
    'draftCreateRoute' => 'branch-admin.sales.create',
    'draftDeleteRoute' => 'branch-admin.sales.draft.destroy',
    'accent' => 'amber',
])
@endsection

@section('content')
@php
    $statusFilter = $statusFilter ?? 'all';
    $statusTabs = ['all' => 'All Sales', 'paid' => 'Completed Sales', 'pending' => 'Billed Sales', 'partially_paid' => 'Partially Paid Sales'];
    $statusBadge = fn ($status) => match ($status) {
        'paid' => 'bg-green-100 text-green-800',
        'partially_paid' => 'bg-blue-100 text-blue-800',
        default => 'bg-amber-100 text-amber-800',
    };
@endphp
<div class="bg-white rounded-xl shadow p-4 mb-6">
    <form method="GET" class="flex gap-3 items-end flex-wrap">
        <input type="hidden" name="payment_status" value="{{ $statusFilter }}">
        <input type="date" name="date_from" value="{{ request('date_from') }}" class="px-3 py-2 border rounded-lg text-sm" onchange="this.form.submit()">
        <input type="date" name="date_to" value="{{ request('date_to') }}" class="px-3 py-2 border rounded-lg text-sm" onchange="this.form.submit()">
        <select name="cashier_id" class="px-3 py-2 border rounded-lg text-sm">
            <option value="">All Cashiers</option>
            @foreach($cashiers as $c)
                <option value="{{ $c->id }}" {{ request('cashier_id') == $c->id ? 'selected' : '' }}>{{ $c->name }}</option>
            @endforeach
        </select>
        <button type="submit" style="background-color: #F89A1E;" class="text-white px-4 py-2 rounded-lg text-sm"><i class="fas fa-filter mr-1"></i> Filter</button>
    </form>
    <div class="flex flex-wrap items-center gap-2 mt-3 border-t pt-3">
        <span class="text-xs text-gray-400">Sales category:</span>
        @foreach($statusTabs as $key => $label)
            <a href="{{ route('branch-admin.sales.index', array_filter(['date_from' => request('date_from'), 'date_to' => request('date_to'), 'cashier_id' => request('cashier_id'), 'payment_status' => $key === 'all' ? null : $key], fn ($v) => $v !== null && $v !== '')) }}"
               class="{{ $statusFilter === $key ? 'px-2.5 py-1 rounded-lg text-xs font-semibold bg-gray-800 text-white' : 'px-2.5 py-1 rounded-lg text-xs font-medium text-gray-600 hover:bg-gray-100 border border-gray-200' }}"><span class="inline-block w-2 h-2 rounded-full {{ \App\Services\Invoices\InvoicePaymentService::statusDotClass($key) }} mr-1.5 align-middle"></span><span class="align-middle">{{ $label }}</span></a>
        @endforeach
    </div>
</div>

<div class="bg-white rounded-xl shadow p-4 mb-6">
    <p class="text-sm text-gray-500">Total Sales: <strong class="text-lg text-green-700">TZS {{ number_format($totalSales) }}</strong></p>
</div>


@include('partials.sales-colour-key')

<div class="bg-white rounded-xl shadow overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50"><tr>
                <th class="text-left py-3 px-4">Sale #</th>
                <th class="text-left px-4">Cashier</th>
                <th class="text-left px-4">Customer</th>
                <th class="text-left px-4">Items Bought</th>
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
                        <td class="px-4">{{ $sale->cashier->name }}</td>
                        <td class="px-4 text-gray-500">{{ $sale->customer?->name ?? 'Walk-in' }}</td>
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
                        <td class="px-4 text-xs text-gray-600">{{ $sale->payment_summary ?? $sale->payment_method ?? 'N/A' }}</td>
                        <td class="px-4 text-right font-medium">TZS {{ number_format($sale->total) }}</td>
                        <td class="px-4 text-right text-gray-700">TZS {{ number_format($sale->amount_paid ?? 0) }}</td>
                        <td class="px-4 text-right {{ ($sale->balance ?? 0) > 0 ? 'font-semibold text-amber-700' : 'text-gray-400' }}">TZS {{ number_format($sale->balance ?? 0) }}</td>
                        <td class="px-4"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $statusBadge($sale->payment_status_normalised ?? 'pending') }}">{{ \App\Services\Invoices\InvoicePaymentService::statusLabel($sale->payment_status_normalised ?? 'pending') }}</span></td>
                        <td class="px-4 text-gray-500">{{ \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</td>
                        <td class="px-4 text-center">
                            <div class="inline-flex items-center justify-center gap-3">
                                <a href="{{ route('branch-admin.sales.show', $sale->id) }}" class="text-blue-600 hover:underline" title="View sale"><i class="fas fa-eye"></i></a>
                                @include('partials.invoice-link', ['saleId' => $sale->id, 'compact' => true])
                                @if(($sale->balance ?? 0) > 0.005)
                                    <a href="{{ route('invoices.sales.pay', $sale->id) }}" class="text-amber-700 hover:underline text-xs font-semibold" title="Pay Invoice"><i class="fas fa-money-bill-wave mr-1"></i>Pay</a>
                                @endif
                                @include('partials.sale-change-actions', [
                                    'sale' => $sale,
                                    'editRoute' => 'branch-admin.sales.edit',
                                    'destroyRoute' => 'branch-admin.sales.destroy',
                                ])
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="11" class="py-8 text-center text-gray-400">No sales found</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    </div>
@endsection
