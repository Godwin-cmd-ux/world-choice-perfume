@extends('layouts.app')
@section('title', 'Sales')
@section('header', 'Sales')

@section('content')
<div class="bg-white rounded-xl shadow p-4 mb-6">
    <form method="GET" class="flex gap-3 items-end flex-wrap">
        <div>
            <label class="block text-xs text-gray-500 mb-1">From</label>
            <input type="date" name="date_from" value="{{ request('date_from') }}" class="px-3 py-2 border rounded-lg text-sm" onchange="this.form.submit()">
        </div>
        <div>
            <label class="block text-xs text-gray-500 mb-1">To</label>
            <input type="date" name="date_to" value="{{ request('date_to') }}" class="px-3 py-2 border rounded-lg text-sm" onchange="this.form.submit()">
        </div>
        <div>
            <label class="block text-xs text-gray-500 mb-1">Branch</label>
            <select name="branch_id" class="px-3 py-2 border rounded-lg text-sm">
                <option value="">All Branches</option>
                @foreach($branches as $branch)
                    <option value="{{ $branch->id }}" {{ request('branch_id') == $branch->id ? 'selected' : '' }}>{{ $branch->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs text-gray-500 mb-1">Source</label>
            <select name="source" class="px-3 py-2 border rounded-lg text-sm">
                <option value="">All Sales</option>
                <option value="website" {{ request('source') === 'website' ? 'selected' : '' }}>From Website</option>
                <option value="branch" {{ request('source') === 'branch' ? 'selected' : '' }}>Branch (POS)</option>
            </select>
        </div>
        <button type="submit" style="background-color: #F89A1E;" class="text-white px-4 py-2 rounded-lg text-sm"><i class="fas fa-filter mr-1"></i> Filter</button>
        <a href="{{ route('super-admin.sales.index') }}" class="text-gray-500 hover:text-gray-700 text-sm px-3 py-2">Reset</a>
    </form>
</div>

<div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
    <div class="bg-white rounded-xl shadow p-5 text-center">
        <p class="text-2xl font-bold text-green-600">TZS {{ number_format($totalSales) }}</p>
        <p class="text-sm text-gray-500 mt-1">Total Sales</p>
    </div>
    <div class="bg-white rounded-xl shadow p-5 text-center">
        <p class="text-2xl font-bold text-blue-600">{{ $totalTransactions }}</p>
        <p class="text-sm text-gray-500 mt-1">Transactions</p>
    </div>
    <div class="bg-white rounded-xl shadow p-5 text-center">
        <p class="text-2xl font-bold text-amber-600">{{ $websiteTransactions }}</p>
        <p class="text-sm text-gray-500 mt-1">From Website</p>
    </div>
</div>

<div class="bg-white rounded-xl shadow overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="text-left py-3 px-4">Sale #</th>
                    <th class="text-left px-4">Branch</th>
                    <th class="text-left px-4">Cashier</th>
                    <th class="text-left px-4">Customer</th>
                    <th class="text-right px-4">Items</th>
                    <th class="text-left px-4">Payment</th>
                    <th class="text-right px-4">Total</th>
                    <th class="text-left px-4">Source</th>
                    <th class="text-left px-4">Date</th>
                    <th class="text-center px-4">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($sales as $sale)
                    <tr class="border-t hover:bg-gray-50">
                        <td class="py-3 px-4 font-medium">{{ $sale->sale_number }}</td>
                        <td class="px-4">{{ $sale->branch->name ?? '—' }}</td>
                        <td class="px-4">{{ $sale->cashier->name ?? '—' }}</td>
                        <td class="px-4 text-gray-500">{{ $sale->customer->name ?? 'Walk-in' }}</td>
                        <td class="px-4 text-right">{{ $sale->items_count ?? 0 }}</td>
                        <td class="px-4 text-xs text-gray-600">{{ $sale->payment_summary ?? $sale->payment_method ?? 'N/A' }}</td>
                        <td class="px-4 text-right font-medium">TZS {{ number_format($sale->total) }}</td>
                        <td class="px-4">
                            @if($sale->is_website)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-800">
                                    <i class="fas fa-globe"></i> From Website
                                </span>
                            @else
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600">Branch</span>
                            @endif
                        </td>
                        <td class="px-4 text-gray-500">{{ \Carbon\Carbon::parse($sale->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</td>
                        <td class="px-4 text-center">
                            <div class="inline-flex items-center justify-center gap-3">
                                <a href="{{ route('super-admin.sales.show', $sale->id) }}" class="text-blue-600 hover:underline" title="View sale"><i class="fas fa-eye"></i></a>
                                @include('partials.invoice-link', ['saleId' => $sale->id, 'compact' => true])
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="10" class="py-8 text-center text-gray-400">No sales found</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
