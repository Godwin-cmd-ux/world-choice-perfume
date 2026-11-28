@extends('stock-manager.layouts.app')
@section('title', 'Stock Manager Dashboard')
@section('header', 'Stock Manager Dashboard')

@section('content')
@php
    $ordersAvailable = \App\Support\BranchAccess::canAccessOrders(auth()->user()->branch_id, auth()->user()->role);
    $showBottleStock = $canManageBottleStock ?? !($isProductsOnly ?? false);
    $showOilStock = $canManageOilStock ?? !($isProductsOnly ?? false);
    $bottleVolumeText = !empty($bottleVolumes ?? []) ? implode(', ', $bottleVolumes) : 'all volumes';
@endphp
@if($ordersAvailable && ($pendingOrders ?? 0) > 0 && !($inCrossBranch ?? false))
    <a href="{{ route('stock-manager.orders.index', ['status' => 'pending']) }}" class="block mb-8 bg-amber-50 border border-amber-300 rounded-xl px-5 py-4 hover:bg-amber-100 transition flex items-center justify-between gap-3">
        <span class="flex items-center gap-3">
            <span class="w-10 h-10 bg-amber-500 text-white rounded-lg flex items-center justify-center"><i class="fas fa-clock"></i></span>
            <span>
                <span class="block font-semibold text-gray-800">Pending Orders</span>
                <span class="block text-sm text-gray-500">{{ $pendingOrders }} order(s) waiting — go to orders to process them</span>
            </span>
        </span>
        <span class="flex items-center gap-2 text-amber-700 font-bold">{{ $pendingOrders }} <i class="fas fa-arrow-right"></i></span>
    </a>
@endif
{{-- Stats Cards --}}    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 mb-8">
    {{-- Product Stock --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <div class="flex items-center justify-between">
            <div>
                {{-- Units, not product types: one product holding 30 items reads 30. --}}
                <p class="text-sm font-medium text-gray-500">Total Product Units</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ number_format($totalProductItems) }}</p>
                <p class="text-xs text-gray-400 mt-1">Across {{ number_format($totalProductTypes) }} product(s)</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-blue-50 flex items-center justify-center">
                <i class="fas fa-box text-blue-500 text-xl"></i>
            </div>
        </div>
        {{-- Always a link: with none low it opens an empty list, which still
             answers the question the card asks. --}}
        <a href="{{ route('stock-manager.product-stock.low-stock') }}"
           class="mt-3 flex items-center gap-2 text-xs {{ $lowStockProducts > 0 ? 'text-red-500 font-medium hover:text-red-700' : 'text-gray-400 hover:text-gray-600' }}">
            <i class="fas fa-exclamation-triangle"></i>
            {{ $lowStockProducts }} product(s) low stock
            <i class="fas fa-arrow-right ml-auto"></i>
        </a>
    </div>

    @if($showBottleStock)
    {{-- Bottle Stock --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-gray-500">Total Bottles</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ number_format($totalBottles) }}</p>
                <p class="text-xs text-gray-400 mt-1">Across {{ $bottleVolumeText }}</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-amber-50 flex items-center justify-center">
                <i class="fas fa-wine-bottle text-amber-500 text-xl"></i>
            </div>
        </div>
    </div>
    @endif

    @if($showOilStock)
    {{-- Oil Fragrance --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-gray-500">Oil Fragrances</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ number_format($totalOilFragrances) }}</p>
                <p class="text-xs text-gray-400 mt-1">Bottles in stock</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-purple-50 flex items-center justify-center">
                <i class="fas fa-flask text-purple-500 text-xl"></i>
            </div>
        </div>
    </div>
    @endif

    {{-- My Sales Today: this manager's own sales, never the branch's takings.
         Hidden while monitoring another branch, where sales are read-only. --}}
    @unless($inCrossBranch ?? false)
    <a href="{{ route('stock-manager.sales.index') }}" class="block bg-white rounded-xl shadow-sm border border-gray-200 p-6 hover:shadow-md transition">
        <div class="flex items-center justify-between">
            <div>
                <p class="text-sm font-medium text-gray-500">My Sales Today</p>
                <p class="text-2xl font-bold text-gray-800 mt-1">{{ number_format($mySalesTodayCount) }}</p>
                <p class="text-xs text-gray-400 mt-1">TZS {{ number_format($mySalesTodayTotal) }}</p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-emerald-50 flex items-center justify-center">
                <i class="fas fa-receipt text-emerald-500 text-xl"></i>
            </div>
        </div>
        <p class="mt-3 flex items-center gap-2 text-xs text-gray-400">
            Sales you committed today
            <i class="fas fa-arrow-right ml-auto"></i>
        </p>
    </a>
    @endunless

    {{-- Quick Actions --}}
    <div class="bg-gradient-to-br from-emerald-500 to-emerald-600 rounded-xl shadow-sm p-6 text-white">
        <p class="text-sm font-medium text-emerald-100">Quick Actions</p>
        <div class="mt-3 space-y-2">
            @if($inCrossBranch ?? false)
                <p class="text-sm text-emerald-100"><i class="fas fa-eye mr-2"></i> Read-only monitoring</p>
            @else
            <a href="{{ route('stock-manager.product-stock.entry') }}" class="block text-sm text-white hover:text-emerald-100">
                <i class="fas fa-plus mr-2"></i> Add Product Stock
            </a>
            @if($showBottleStock)
            <a href="{{ route('stock-manager.bottle-stock-in') }}" class="block text-sm text-white hover:text-emerald-100">
                <i class="fas fa-plus mr-2"></i> Add Bottle Stock
            </a>
            @endif
            @if($showOilStock)
            <a href="{{ route('stock-manager.oil-fragrance-stock-in') }}" class="block text-sm text-white hover:text-emerald-100">
                <i class="fas fa-plus mr-2"></i> Add Oil Fragrance
            </a>
            @endif
            @endif
        </div>
    </div>
</div>

@if($ordersAvailable)
{{-- Orders Summary (sales figures are intentionally not shown here) --}}
<div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-8">
    <div class="flex items-center justify-between mb-4">
        <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wider">
            <i class="fas fa-shopping-bag text-amber-500 mr-2"></i> Orders Summary
        </h3>
        <a href="{{ route('stock-manager.orders.index') }}" class="text-xs font-medium text-amber-600 hover:text-amber-800">
            View orders <i class="fas fa-arrow-right ml-1"></i>
        </a>
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="p-4 bg-amber-50 rounded-lg">
            <p class="text-lg font-bold text-amber-700">{{ number_format($pendingOrders) }}</p>
            <p class="text-xs text-amber-600 mt-0.5">Pending</p>
        </div>
        <div class="p-4 bg-blue-50 rounded-lg">
            <p class="text-lg font-bold text-blue-700">{{ number_format($openOrders) }}</p>
            <p class="text-xs text-blue-600 mt-0.5">In progress</p>
        </div>
        <div class="p-4 bg-gray-50 rounded-lg">
            <p class="text-lg font-bold text-gray-800">{{ number_format($ordersToday) }}</p>
            <p class="text-xs text-gray-500 mt-0.5">Orders today</p>
        </div>
    </div>
</div>
@endif

{{-- Bottle / oil breakdown --}}
@if($showBottleStock || $showOilStock)
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-8">
    @if($showBottleStock)
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wider mb-4">
            <i class="fas fa-wine-bottle text-amber-500 mr-2"></i> Bottle Stock by Volume
        </h3>
        <div class="space-y-3">
            @forelse($bottleStock as $bottle)
                <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-lg bg-amber-50 flex items-center justify-center">
                            <i class="fas fa-flask text-amber-500"></i>
                        </div>
                        <span class="font-medium text-gray-700">{{ $bottle['volume'] }}</span>
                    </div>
                    <span class="font-bold text-gray-800">{{ number_format($bottle['quantity'] ?? 0) }}</span>
                </div>
            @empty
                <p class="text-sm text-gray-400 text-center py-4">No bottle stock recorded yet.</p>
            @endforelse
        </div>
    </div>
    @endif

    @if($showOilStock)
    {{-- Oil Fragrance Breakdown --}}
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wider mb-4">
            <i class="fas fa-flask text-purple-500 mr-2"></i> Oil Fragrance Stock
        </h3>
        <div class="space-y-3">
            @forelse($oilStock as $oil)
                <div class="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                    <div class="flex items-center gap-3">
                        <div class="w-10 h-10 rounded-lg bg-purple-50 flex items-center justify-center">
                            <i class="fas fa-flask text-purple-500"></i>
                        </div>
                        <span class="font-medium text-gray-700">{{ $oil['name'] }}</span>
                    </div>
                    <span class="font-bold text-gray-800">{{ number_format($oil['quantity'] ?? 0) }}</span>
                </div>
            @empty
                <p class="text-sm text-gray-400 text-center py-4">No oil fragrance stock recorded yet.</p>
            @endforelse
        </div>
    </div>
    @endif
</div>
@endif

{{-- Recent Movements --}}
@if($showBottleStock)
<div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
    <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wider mb-4">
        <i class="fas fa-history text-gray-400 mr-2"></i> Recent Bottle Movements
    </h3>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="text-left py-3 px-4">Date</th>
                    <th class="text-left px-4">Volume</th>
                    <th class="text-left px-4">Type</th>
                    <th class="text-right px-4">Quantity</th>
                    <th class="text-left px-4">Reason</th>
                    <th class="text-left px-4">By</th>
                </tr>
            </thead>
            <tbody>
                @forelse($recentBottleMovements as $m)
                    <tr class="border-t hover:bg-gray-50">
                        <td class="py-3 px-4 text-gray-500">{{ \Carbon\Carbon::parse($m->created_at)->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') }}</td>
                        <td class="px-4 font-medium">{{ $m->volume }}</td>
                        <td class="px-4">
                            @if($m->type === 'stock_in')
                                <span class="px-2 py-0.5 rounded-full text-xs bg-green-100 text-green-700">Stock In</span>
                            @elseif($m->type === 'stock_out')
                                <span class="px-2 py-0.5 rounded-full text-xs bg-blue-100 text-blue-700">Stock Out</span>
                            @else
                                <span class="px-2 py-0.5 rounded-full text-xs bg-red-100 text-red-700">Broken</span>
                            @endif
                        </td>
                        <td class="px-4 text-right font-medium">{{ $m->quantity }}</td>
                        <td class="px-4 text-gray-500">{{ $m->reason ?? '-' }}</td>
                        <td class="px-4 text-gray-500">{{ $m->performedBy->name ?? '-' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-8 text-center text-gray-400">No recent movements</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endif
@endsection
