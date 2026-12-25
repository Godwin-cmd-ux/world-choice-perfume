@extends('layouts.app')
@section('title', 'My Sales')
@section('header', 'My Sales')

@section('header-actions')
    <a href="{{ route('seller.sales.create') }}" style="background-color: #F89A1E;" class="hover:opacity-90 text-white px-4 py-2 rounded-lg text-sm font-medium">
        <i class="fas fa-plus mr-1"></i> New Sale
    </a>
@include('partials.sale-drafts-panel', [
    'drafts' => $drafts ?? [],
    'draftCreateRoute' => 'seller.sales.create',
    'draftDeleteRoute' => 'seller.sales.draft.destroy',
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
    <form method="GET" class="flex gap-3 items-end">
        <input type="hidden" name="payment_status" value="{{ $statusFilter }}">
        <input type="date" name="date_from" value="{{ request('date_from') }}" class="px-3 py-2 border rounded-lg text-sm" onchange="this.form.submit()">
        <input type="date" name="date_to" value="{{ request('date_to') }}" class="px-3 py-2 border rounded-lg text-sm" onchange="this.form.submit()">
        <button type="submit" style="background-color: #F89A1E;" class="text-white px-4 py-2 rounded-lg text-sm"><i class="fas fa-filter mr-1"></i> Filter</button>
    </form>
    <div class="flex flex-wrap items-center gap-2 mt-3 border-t pt-3">
        <span class="text-xs text-gray-400">Sales category:</span>
        @foreach($statusTabs as $key => $label)
            <a href="{{ route('seller.sales.index', array_filter(['date_from' => request('date_from'), 'date_to' => request('date_to'), 'payment_status' => $key === 'all' ? null : $key], fn ($v) => $v !== null && $v !== '')) }}"
               class="{{ $statusFilter === $key ? 'px-2.5 py-1 rounded-lg text-xs font-semibold bg-gray-800 text-white' : 'px-2.5 py-1 rounded-lg text-xs font-medium text-gray-600 hover:bg-gray-100 border border-gray-200' }}"><span class="inline-block w-2 h-2 rounded-full {{ \App\Services\Invoices\InvoicePaymentService::statusDotClass($key) }} mr-1.5 align-middle"></span><span class="align-middle">{{ $label }}</span></a>
        @endforeach
    </div>
</div>

@include('partials.sales-colour-key')

<div class="bg-white rounded-xl shadow overflow-hidden">
    <div class="px-4 py-3 border-b flex items-center justify-between">
        <span class="text-sm text-gray-500">Total: TZS {{ number_format($totalSales) }}</span>
        <span class="text-sm text-gray-500">{{ $sales->count() }} sales</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="text-left py-3 px-4">Sale #</th>
                    <th class="text-left px-4">Customer</th>
                    <th class="text-left px-4">Items Bought</th>
                    <th class="text-left px-4">Type</th>
                    <th class="text-right px-4">Total</th>
                    <th class="text-right px-4">Paid</th>
                    <th class="text-right px-4">Balance</th>
                    <th class="text-left px-4">Status</th>
                    <th class="text-left px-4">Date</th>
                    <th class="text-center px-4">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sales as $sale)
                    <tr class="border-t {{ \App\Services\Invoices\InvoicePaymentService::statusRowClass($sale->payment_status_normalised ?? 'pending') }}">
                        <td class="py-3 px-4 font-medium">
                            <a href="{{ route('seller.sales.show', $sale->id) }}" class="text-cyan-700 hover:underline">{{ $sale->sale_number ?? '—' }}</a>
                                @include('partials.invoice-link', ['saleId' => $sale->id, 'compact' => true])
                        </td>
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
                        <td class="px-4"><span class="px-2 py-0.5 rounded-full text-xs {{ ($sale->sale_type ?? '') === 'wholesale' ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800' }}">{{ ucfirst($sale->sale_type ?? 'retail') }}</span></td>
                        <td class="px-4 text-right font-medium">TZS {{ number_format($sale->total ?? 0) }}</td>
                        <td class="px-4 text-right text-gray-700">TZS {{ number_format($sale->amount_paid ?? 0) }}</td>
                        <td class="px-4 text-right {{ ($sale->balance ?? 0) > 0 ? 'font-semibold text-amber-700' : 'text-gray-400' }}">TZS {{ number_format($sale->balance ?? 0) }}</td>
                        <td class="px-4"><span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $statusBadge($sale->payment_status_normalised ?? 'pending') }}">{{ \App\Services\Invoices\InvoicePaymentService::statusLabel($sale->payment_status_normalised ?? 'pending') }}</span></td>
                        <td class="px-4 text-gray-500 text-xs">{{ $sale->created_at ? \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, H:i') : '—' }}</td>
                        <td class="px-4 text-center">
                            <div class="inline-flex items-center justify-center gap-3">
                                <a href="{{ route('seller.sales.show', $sale->id) }}" class="text-cyan-700 hover:underline" title="View sale"><i class="fas fa-eye"></i></a>
                                @if(($sale->balance ?? 0) > 0.005)
                                    <a href="{{ route('invoices.sales.pay', $sale->id) }}" class="text-amber-700 hover:underline text-xs font-semibold" title="Pay Invoice"><i class="fas fa-money-bill-wave mr-1"></i>Pay</a>
                                @endif
                                @include('partials.sale-change-actions', [
                                    'sale' => $sale,
                                    'editRoute' => 'seller.sales.edit',
                                    'destroyRoute' => 'seller.sales.destroy',
                                ])
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="py-12 text-center text-gray-400"><i class="fas fa-receipt text-3xl mb-2 block"></i>No sales found</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
