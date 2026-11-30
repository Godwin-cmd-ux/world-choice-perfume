@extends('stock-manager.layouts.app')
@section('title', 'Unit Costs')
@section('header', 'Stock Administration — Unit Costs')
@section('header-subtitle', 'HQ Mikocheni · confidential product cost register')

@section('content')
<div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <p class="text-sm font-medium text-gray-500">Pending Unit Costs</p>
        <p class="text-2xl font-bold text-gray-800 mt-1">{{ number_format(count($pending)) }}</p>
        <p class="text-xs text-gray-400 mt-1">Products registered without a cost</p>
    </div>
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <p class="text-sm font-medium text-gray-500">Deadline Passed</p>
        <p class="text-2xl font-bold {{ $overdueCount > 0 ? 'text-red-600' : 'text-gray-800' }} mt-1">{{ number_format($overdueCount) }}</p>
        <p class="text-xs text-gray-400 mt-1">HQ notified after {{ $deadlineHours }} hours</p>
    </div>
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <p class="text-sm font-medium text-gray-500">Assigned Unit Costs</p>
        <p class="text-2xl font-bold text-emerald-700 mt-1">{{ number_format(count($assigned)) }}</p>
        <p class="text-xs text-gray-400 mt-1">Centrally maintained on the product</p>
    </div>
</div>

{{-- Pending --}}
<div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden mb-8">
    <div class="px-5 py-4 border-b border-gray-200 bg-gray-50 flex items-center justify-between">
        <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wider">
            <i class="fas fa-hourglass-half text-amber-500 mr-2"></i> Pending Unit Costs
        </h3>
        <span class="text-xs text-gray-400">Products registered at any branch without a unit cost appear here automatically.</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="text-left py-3 px-4">Image</th>
                    <th class="text-left px-4">Product</th>
                    <th class="text-left px-4">Category</th>
                    <th class="text-left px-4">Registered by</th>
                    <th class="text-left px-4">Registered</th>
                    <th class="text-right px-4">Selling Price</th>
                    <th class="text-left px-4">Unit Cost</th>
                    <th class="text-left px-4">Notify in</th>
                    <th class="text-right px-4">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($pending as $row)
                    <tr class="border-t border-gray-100 hover:bg-gray-50">
                        <td class="py-3 px-4">
                            @if($row['product_image'])
                                <img src="{{ $row['product_image'] }}" class="w-10 h-10 rounded object-cover" alt="">
                            @else
                                <div class="w-10 h-10 rounded bg-gray-200 flex items-center justify-center"><i class="fas fa-image text-gray-400"></i></div>
                            @endif
                        </td>
                        <td class="px-4 font-medium text-gray-800">{{ $row['product_name'] }}</td>
                        <td class="px-4 text-gray-500">{{ $row['product_category'] ?: '—' }}</td>
                        <td class="px-4 text-gray-500">{{ $row['branch_name'] }}</td>
                        <td class="px-4 text-gray-500">{{ $row['registered_at'] ? \Carbon\Carbon::parse($row['registered_at'])->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') : '—' }}</td>
                        <td class="px-4 text-right">TZS {{ number_format($row['selling_price'] ?? 0) }}</td>
                        <td class="px-4">
                            <span class="px-2 py-0.5 rounded-full text-xs bg-amber-100 text-amber-800">Not assigned</span>
                        </td>
                        <td class="px-4">
                            <span class="text-xs font-medium {{ $row['overdue'] ? 'text-red-600' : 'text-gray-600' }}"
                                  data-countdown
                                  data-due="{{ $row['due_at'] ?? '' }}"
                                  data-remaining="{{ $row['remaining_seconds'] ?? '' }}">
                                {{ $row['overdue'] ? 'Deadline passed — HQ notified' : ($row['remaining_seconds'] !== null ? gmdate('H:i:s', $row['remaining_seconds']) : '—') }}
                            </span>
                        </td>
                        <td class="px-4 text-right">
                            <button type="button"
                                class="assign-cost-btn inline-flex items-center gap-1 text-white px-3 py-1.5 rounded text-xs font-medium hover:opacity-90"
                                style="background-color: #F89A1E;"
                                data-url="{{ route('stock-manager.unit-costs.update', $row['product_id']) }}"
                                data-product="{{ $row['product_name'] }}"
                                data-cost="{{ $row['unit_cost'] !== null ? $row['unit_cost'] : '' }}">
                                <i class="fas fa-pen"></i> Assign Cost
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="py-10 text-center text-gray-400">No products are waiting for a unit cost.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Assigned --}}
<div class="bg-white rounded-xl shadow-sm border border-gray-200 overflow-hidden">
    <div class="px-5 py-4 border-b border-gray-200 bg-gray-50 flex items-center justify-between">
        <h3 class="text-sm font-semibold text-gray-700 uppercase tracking-wider">
            <i class="fas fa-check-circle text-emerald-500 mr-2"></i> Assigned Unit Costs
        </h3>
        <span class="text-xs text-gray-400">Unit costs are visible only on this page.</span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-gray-50">
                <tr>
                    <th class="text-left py-3 px-4">Image</th>
                    <th class="text-left px-4">Product</th>
                    <th class="text-left px-4">Registered by</th>
                    <th class="text-right px-4">Unit Cost</th>
                    <th class="text-right px-4">Selling Price</th>
                    <th class="text-left px-4">Last Updated</th>
                    <th class="text-right px-4">Action</th>
                </tr>
            </thead>
            <tbody>
                @forelse($assigned as $row)
                    <tr class="border-t border-gray-100 hover:bg-gray-50">
                        <td class="py-3 px-4">
                            @if($row['product_image'])
                                <img src="{{ $row['product_image'] }}" class="w-10 h-10 rounded object-cover" alt="">
                            @else
                                <div class="w-10 h-10 rounded bg-gray-200 flex items-center justify-center"><i class="fas fa-image text-gray-400"></i></div>
                            @endif
                        </td>
                        <td class="px-4">
                            <span class="font-medium block text-gray-800">{{ $row['product_name'] }}</span>
                            <span class="text-[11px] text-gray-400">{{ $row['product_category'] ?: '—' }}</span>
                        </td>
                        <td class="px-4 text-gray-500">{{ $row['branch_name'] }}</td>
                        <td class="px-4 text-right font-semibold text-gray-800">TZS {{ number_format($row['unit_cost'] ?? 0) }}</td>
                        <td class="px-4 text-right">TZS {{ number_format($row['selling_price'] ?? 0) }}</td>
                        <td class="px-4 text-gray-500">{{ $row['last_updated'] ? \Carbon\Carbon::parse($row['last_updated'])->setTimezone('Africa/Dar_es_Salaam')->format('M d, Y H:i') : '—' }}</td>
                        <td class="px-4 text-right">
                            <button type="button"
                                class="assign-cost-btn inline-flex items-center gap-1 text-white px-3 py-1.5 rounded text-xs font-medium hover:opacity-90"
                                style="background-color: #F89A1E;"
                                data-url="{{ route('stock-manager.unit-costs.update', $row['product_id']) }}"
                                data-product="{{ $row['product_name'] }}"
                                data-cost="{{ $row['unit_cost'] ?? '' }}">
                                <i class="fas fa-pen"></i> Edit
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-10 text-center text-gray-400">No unit costs have been assigned yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

{{-- Assign / edit modal --}}
<div id="unitCostModal" class="fixed inset-0 z-50 bg-black/50 hidden">
    <div class="flex min-h-full items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden">
            <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200 bg-gray-50">
                <div class="flex items-center gap-3">
                    <span class="w-9 h-9 rounded-lg bg-emerald-100 flex items-center justify-center">
                        <i class="fas fa-tag text-emerald-600"></i>
                    </span>
                    <div>
                        <h3 class="text-base font-semibold text-gray-800">Unit Cost</h3>
                        <p id="unitCostProduct" class="text-xs text-gray-500 truncate max-w-[16rem]"></p>
                    </div>
                </div>
                <button type="button" data-modal-close class="text-gray-400 hover:text-gray-600 w-8 h-8 rounded-lg hover:bg-gray-100">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <form id="unitCostForm" method="POST" class="p-5 space-y-4">
                @csrf
                @method('PUT')

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Unit Cost (TZS) *</label>
                    <input type="number" name="unit_cost" id="unitCostInput" required min="0" step="0.01"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                    <p class="text-[11px] text-gray-400 mt-1">Saving this removes the product from the pending queue and records who set it.</p>
                </div>

                <div class="flex justify-end gap-2 pt-1">
                    <button type="button" data-modal-close class="px-4 py-2 rounded-lg text-sm font-medium bg-gray-100 hover:bg-gray-200 text-gray-700">Cancel</button>
                    <button type="submit" style="background-color: #F89A1E;" class="px-5 py-2 rounded-lg text-sm font-medium text-white hover:opacity-90">
                        <i class="fas fa-save mr-1"></i> Save Unit Cost
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        var modal = document.getElementById('unitCostModal');
        var form = document.getElementById('unitCostForm');
        var productEl = document.getElementById('unitCostProduct');
        var input = document.getElementById('unitCostInput');
        if (!modal || !form) return;

        document.querySelectorAll('.assign-cost-btn').forEach(function (button) {
            button.addEventListener('click', function () {
                form.action = button.dataset.url;
                productEl.textContent = button.dataset.product || '';
                input.value = button.dataset.cost || '';
                modal.classList.remove('hidden');
                input.focus();
            });
        });

        modal.querySelectorAll('[data-modal-close]').forEach(function (button) {
            button.addEventListener('click', function () { modal.classList.add('hidden'); });
        });

        // Countdown is display only. Whether a notification is due is decided
        // by the server against notification_due_at; this merely ticks it down.
        function tick() {
            document.querySelectorAll('[data-countdown]').forEach(function (el) {
                var due = el.dataset.due;
                if (!due) return;
                var seconds = Math.floor((new Date(due).getTime() - Date.now()) / 1000);
                if (seconds <= 0) {
                    el.textContent = 'Deadline passed — HQ notified';
                    el.classList.add('text-red-600');
                    return;
                }
                var days = Math.floor(seconds / 86400);
                var hours = Math.floor((seconds % 86400) / 3600);
                var minutes = Math.floor((seconds % 3600) / 60);
                var secs = seconds % 60;
                el.textContent = (days > 0 ? days + 'd ' : '') + hours + 'h ' + minutes + 'm ' + secs + 's';
            });
        }
        tick();
        setInterval(tick, 1000);
    })();
</script>
@endpush
