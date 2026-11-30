<aside id="sidebar" class="sidebar bg-gradient-to-b from-gray-900 via-gray-800 to-gray-900 text-white flex-shrink-0 flex flex-col">
    @php
        $smScope = new \App\Services\StockManagerScope();
        $stockManagerIsProductsOnly = $smScope->isProductsOnlyStockManager();
        $stockManagerCanBottle = $smScope->canManageBottleStock();
        $stockManagerCanOil = $smScope->canManageOilFragranceStock();
        $stockManagerCanAccessories = $smScope->canManageBottleAccessoriesStock();
        $stockManagerIsKinondoni = $smScope->isKinondoniStockManager();
        $stockManagerIsCrossBranchMonitor = $smScope->isCrossBranchMonitor();
        $stockManagerInCrossBranch = $smScope->inCrossBranchMode();
        $stockManagerActiveBranch = $smScope->activeBranchName();
        $stockManagerCanUnitCosts = \App\Services\ProductCostService::canManageUnitCosts();
    @endphp

    {{-- Logo --}}
    <div class="p-5 border-b border-gray-700">
        <a href="{{ route('stock-manager.dashboard') }}" class="flex items-center gap-3">
            <img src="{{ asset('our_logo.jpeg') }}" alt="Logo" class="w-10 h-10 rounded-lg object-cover border-2 border-emerald-500">
            <div>
                <h1 class="font-bold text-sm tracking-wide">WORLD CHOICE PERFUMES</h1>
                <p class="text-[10px] text-emerald-400 tracking-widest uppercase">Stock Manager</p>
            </div>
        </a>

        @if($stockManagerInCrossBranch)
            <div class="mt-3 px-3 py-2 rounded-lg bg-emerald-500/10 border border-emerald-500/30">
                <p class="text-[10px] text-emerald-300 uppercase tracking-widest">Monitoring</p>
                <p class="text-sm font-semibold text-white truncate">{{ $stockManagerActiveBranch }}</p>
                <a href="{{ route('stock-manager.cross-branch.exit') }}" class="inline-flex items-center gap-1 mt-1.5 text-[11px] text-emerald-300 hover:text-white">
                    <i class="fas fa-arrow-left text-[10px]"></i> Exit branch
                </a>
            </div>
        @endif
    </div>

    {{-- Navigation --}}
    <nav class="flex-1 p-4 space-y-1">
        <a href="{{ route('stock-manager.dashboard') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.dashboard') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-tachometer-alt w-5 text-center"></i>
            <span>Dashboard</span>
        </a>

        <a href="{{ route('stock-manager.notifications.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.notifications.*') ? 'bg-amber-600 text-white shadow-lg shadow-amber-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-bell w-5 text-center"></i>
            <span>Notifications</span>
            @include('partials.nav-badge', ['key' => 'notifications', 'class' => 'bg-amber-500'])
        </a>

        <div class="pt-3 mt-3 border-t border-gray-700">
            <p class="px-3 text-[10px] font-semibold text-gray-500 uppercase tracking-widest mb-2">Stock Management</p>
        </div>

        <a href="{{ route('stock-manager.sales.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.sales.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-receipt w-5 text-center"></i>
            <span>Sales</span>
        </a>

        @if(\App\Support\BranchAccess::canAccessOrders(auth()->user()->branch_id, auth()->user()->role))
        <a href="{{ route('stock-manager.orders.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.orders.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-clipboard-list w-5 text-center"></i>
            <span>Orders</span>
            @include('partials.nav-badge', ['key' => 'orders', 'class' => 'bg-emerald-500'])
        </a>
        @endif

        <a href="{{ route('stock-manager.products.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.products.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-box w-5 text-center"></i>
            <span>Products</span>
        </a>

        @if($stockManagerCanUnitCosts)
        <a href="{{ route('stock-manager.unit-costs.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.unit-costs.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-tags w-5 text-center"></i>
            <span>Unit Costs</span>
        </a>
        @endif

        <a href="{{ route('stock-manager.product-stock') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.product-stock*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-box w-5 text-center"></i>
            <span>Product Stock</span>
        </a>

        @if($stockManagerIsCrossBranchMonitor)
            <a href="{{ route('stock-manager.cross-branch') }}"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.cross-branch*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
                <i class="fas fa-code-branch w-5 text-center"></i>
                <span>Cross-Branch Stock</span>
            </a>
        @endif

        @if($stockManagerCanBottle)
        <a href="{{ route('stock-manager.bottle-stock') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.bottle-stock*', 'stock-manager.bottle-movements', 'stock-manager.bottle-broken') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-wine-bottle w-5 text-center"></i>
            <span>Bottle Stock</span>
            @if($stockManagerIsProductsOnly)
                <span class="ml-auto text-[10px] text-amber-300">10ml</span>
            @endif
        </a>

        @if($stockManagerCanOil)
        <a href="{{ route('stock-manager.oil-fragrance') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.oil-fragrance*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-flask w-5 text-center"></i>
            <span>Oil Fragrance</span>
        </a>
        @endif

        @if($stockManagerCanAccessories)
        <a href="{{ route('stock-manager.bottle-accessories.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.bottle-accessories.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-cogs w-5 text-center"></i>
            <span>Bottle Accessories</span>
        </a>
        @endif
        @endif

        <div class="pt-3 mt-3 border-t border-gray-700">
            <p class="px-3 text-[10px] font-semibold text-gray-500 uppercase tracking-widest mb-2">Transfers</p>
        </div>

        <a href="{{ route('stock-manager.stock-transfers.index') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.stock-transfers.index', 'stock-manager.stock-transfers.show', 'stock-manager.stock-transfers.create') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-arrow-right-arrow-left w-5 text-center"></i>
            <span>Stock Transfers</span>
        </a>

        <a href="{{ route('stock-manager.stock-transfers.incoming') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.stock-transfers.incoming') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-inbox w-5 text-center"></i>
            <span>Pending Incoming Stock</span>
            @include('partials.nav-badge', ['key' => 'transfers', 'class' => 'bg-red-500'])
        </a>

        @if($stockManagerIsKinondoni)
            <a href="{{ route('stock-manager.returned-stock.index') }}"
               class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.returned-stock.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
                <i class="fas fa-box-open w-5 text-center"></i>
                <span>Returned Stock</span>
                @include('partials.nav-badge', ['key' => 'returns', 'class' => 'bg-red-500'])
            </a>
        @endif

        <a href="{{ route('stock-manager.stock-transfers.returns') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('stock-manager.stock-transfers.returns', 'stock-manager.stock-transfers.lost-form') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-undo w-5 text-center"></i>
            <span>Returned Items</span>
        </a>

        <div class="pt-4 mt-4 border-t border-gray-700">
            <p class="px-3 text-[10px] font-semibold text-gray-500 uppercase tracking-widest mb-2">Account</p>
        </div>
        <a href="{{ route('profile.edit') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium transition-all duration-200 {{ request()->routeIs('profile.*') ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-600/30' : 'text-gray-300 hover:bg-gray-700 hover:text-white' }}">
            <i class="fas fa-user-cog w-5 text-center"></i>
            <span>Profile</span>
        </a>
        <a href="{{ route('logout') }}"
           class="flex items-center gap-3 px-3 py-2.5 rounded-lg text-sm font-medium text-gray-300 hover:bg-red-600/20 hover:text-red-400 transition-all duration-200">
            <i class="fas fa-sign-out-alt w-5 text-center"></i>
            <span>Logout</span>
        </a>
    </nav>

    {{-- User Info --}}
    <div class="p-4 border-t border-gray-700">
        <div class="flex items-center gap-3">
            @if(auth()->user()->profile_picture)
                <img src="{{ auth()->user()->profile_picture }}" alt="" class="w-9 h-9 rounded-full object-cover ring-2 ring-emerald-500">
            @else
                <div class="w-9 h-9 rounded-full bg-emerald-600 flex items-center justify-center text-sm font-bold ring-2 ring-emerald-400">
                    {{ substr(auth()->user()->name, 0, 1) }}
                </div>
            @endif
            <div class="flex-1 min-w-0">
                <p class="text-sm font-medium truncate">{{ auth()->user()->name }}</p>
                <p class="text-[10px] text-emerald-400 uppercase tracking-wider">Stock Manager</p>
            </div>
        </div>
    </div>
</aside>