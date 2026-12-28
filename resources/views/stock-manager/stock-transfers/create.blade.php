@extends('stock-manager.layouts.app')
@section('title', 'Transfer ' . $type_label)
@section('header', 'Transfer ' . $type_label)
@section('header-subtitle', 'From ' . $fromBranchName)

@php
    $crossMode = (new \App\Services\StockManagerScope())->inCrossBranchMode();

    // Normalize the controller options into flat select choices.
    $viewOptions = collect($options ?? [])->map(function ($o) use ($type) {
        if ($type === 'product') {
            return [
                'key' => (string) ($o['product_id'] ?? ''),
                'label' => ($o['name'] ?? 'Product') . ($o['brand'] ? " ({$o['brand']})" : ''),
                'available' => (int) ($o['available'] ?? 0),
                'product_id' => (int) ($o['product_id'] ?? 0),
                'category' => $o['category'] ?? null,
            ];
        }
        if ($type === 'bottle') {
            return [
                'key' => ($o['volume'] ?? '') . '|' . ($o['variant'] ?? ''),
                'label' => ($o['volume'] ?? '') . ' — ' . ($o['variant_label'] ?? ''),
                'available' => (int) ($o['available'] ?? 0),
                'volume' => $o['volume'] ?? '',
                'variant' => $o['variant'] ?? '',
            ];
        }
        if ($type === 'oil_fragrance') {
            return [
                'key' => ($o['name'] ?? '') . '|' . ($o['volume'] ?? ''),
                'label' => ($o['name'] ?? '') . ($o['volume'] !== '' ? " ({$o['volume']}ml)" : ''),
                'available' => (int) ($o['available'] ?? 0),
                'name' => $o['name'] ?? '',
                'volume' => (string) ($o['volume'] ?? ''),
            ];
        }
        return [
            'key' => ($o['type'] ?? '') . '|' . ($o['color'] ?? ''),
            'label' => ucfirst(str_replace('_', ' ', $o['type'] ?? '')) . ' — ' . ucfirst($o['color'] ?? ''),
            'available' => (int) ($o['available'] ?? 0),
            'type' => $o['type'] ?? '',
            'color' => $o['color'] ?? '',
        ];
    })->values()->all();
@endphp

@section('content')
@if($crossMode)
    <div class="bg-white rounded-xl shadow p-10 text-center text-gray-400">
        <i class="fas fa-lock text-3xl mb-3 block"></i>
        <p>Transfers are read-only while monitoring another branch. Exit the branch to create a transfer.</p>
    </div>
@else
<form method="POST" action="{{ route('stock-manager.stock-transfers.store') }}" id="transfer-form">
    @csrf
    <input type="hidden" name="type" value="{{ $type }}">

    @if(count($branches) === 0)
        <div class="bg-white rounded-xl shadow p-10 text-center">
            <i class="fas fa-university text-3xl mb-3 block text-gray-300"></i>
            <p class="text-gray-500">No other active branches are available to receive this type of stock.</p>
        </div>
    @else
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        {{-- Transfer details --}}
        <div class="lg:col-span-1 space-y-6">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                <h3 class="font-semibold text-gray-800 mb-4"><i class="fas fa-route mr-2 text-emerald-600"></i>Transfer Details</h3>

                <label class="block text-sm font-medium text-gray-700 mb-1">To Branch *</label>
                <select name="to_branch_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 bg-white">
                    <option value="">Select branch…</option>
                    @foreach($branches as $branch)
                        <option value="{{ $branch->id }}" {{ old('to_branch_id') == $branch->id ? 'selected' : '' }}>{{ $branch->name }}</option>
                    @endforeach
                </select>
                @error('to_branch_id')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                <h3 class="font-semibold text-gray-800 mb-4"><i class="fas fa-user-tie mr-2 text-emerald-600"></i>Officer (recipient)</h3>

                <label class="block text-sm font-medium text-gray-700 mb-1">Full Name *</label>
                <input type="text" name="officer_name" value="{{ old('officer_name') }}" required maxlength="191"
                    class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm mb-3 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
                    placeholder="e.g. John Mwakyusa">

                <label class="block text-sm font-medium text-gray-700 mb-1">Phone *</label>
                <input type="text" name="officer_phone" value="{{ old('officer_phone') }}" required maxlength="64"
                    class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm mb-3 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
                    placeholder="e.g. 0712 345 678">

                <label class="block text-sm font-medium text-gray-700 mb-1">ID Number</label>
                <input type="text" name="officer_id" value="{{ old('officer_id') }}" maxlength="64"
                    class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm mb-3 focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
                    placeholder="Optional e.g. NIDA/2025/12345">

                <label class="block text-sm font-medium text-gray-700 mb-1">Note</label>
                <textarea name="note" rows="3" maxlength="1000"
                    class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
                    placeholder="Optional note for the recipient branch">{{ old('note') }}</textarea>
            </div>
        </div>

        {{-- Items --}}
        <div class="lg:col-span-2 space-y-6">
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="font-semibold text-gray-800"><i class="fas fa-boxes-stacked mr-2 text-emerald-600"></i>Items</h3>
                    <button type="button" onclick="addRow()" style="background-color: #F89A1E;" class="hover:opacity-90 text-white px-4 py-2 rounded-lg text-sm font-medium">
                        <i class="fas fa-plus mr-1"></i> Add Item
                    </button>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="text-left py-3 px-4">Item</th>
                                @if($type === 'product')
                                    <th class="text-left px-4">{{ ($tracksBottleVariety ?? true) ? 'Bottle Variety' : 'Bottle Volume' }}</th>
                                @endif
                                <th class="text-left px-4">Available</th>
                                <th class="text-right px-4 w-28">Quantity</th>
                                <th class="w-10 px-2"></th>
                            </tr>
                        </thead>
                        <tbody id="transfer-items"></tbody>
                    </table>
                </div>
                <p id="empty-hint" class="text-center text-gray-400 py-8">
                    <i class="fas fa-box-open text-3xl mb-2 block"></i>
                    No items added yet — click <strong>Add Item</strong> to include stock for this transfer.
                </p>
                <p id="quantity-hint" class="text-xs text-gray-500 mt-3"></p>
            </div>

            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-sm text-gray-500">Total transfer quantity</p>
                    <p id="total-qty" class="text-2xl font-bold text-emerald-700">0</p>
                </div>
                <button type="submit" disabled id="submit-btn" class="disabled:opacity-50 disabled:cursor-not-allowed text-white px-6 py-3 rounded-lg text-sm font-semibold hover:opacity-90"
                    style="background-color: #F89A1E;">
                    <i class="fas fa-paper-plane mr-1"></i> Create Transfer
                </button>
            </div>
        </div>
    </div>
    @endif
</form>
@endif
@endsection

@push('scripts')
@if(!$crossMode && count($branches) > 0)
<script>
    const TYPE = @json($type);
    const OPTIONS = @json($viewOptions);
    const BOTTLE_VARIETIES = @json($productVarieties ?? []);
    const BOTTLE_VOLUME_CHOICES = @json($bottleVolumeChoices ?? []);
    // Products-based branches (Head Quarters-Mikocheni) ship complete products:
    // the volume is listed, but there is no box / logo / colour to pick and no
    // bottle stock to check.
    const TRACKS_VARIETY = @json($tracksBottleVariety ?? true);
    const OLD_ITEMS = @json(old('items') ?? []);

    const FIELD_NAMES = {
        product: ['product_id'],
        bottle: ['volume', 'variant'],
        oil_fragrance: ['name', 'volume'],
        bottle_accessories: ['type', 'color'],
    };

    const state = { rows: [], nextId: 1 };

    function optionBy(key) {
        return OPTIONS.find(o => String(o.key) === String(key)) || null;
    }

    function addRow() {
        state.rows.push({ id: state.nextId++, key: '', volume: '', variant: '', price: '', qty: '' });
        render();
    }

    function removeRow(id) {
        state.rows = state.rows.filter(r => r.id !== id);
        render();
    }

    function setItem(id, key) {
        const row = state.rows.find(r => r.id === id);
        if (row) {
            row.key = key;
            // Oil fragrance products are bottled in several volumes/varieties —
            // reset the picked variety when the product changes.
            row.volume = '';
            row.variant = '';
            render();
        }
    }

    // ---- Searchable item picker -----------------------------------------
    // The item list can be long, so instead of a plain <select> each row gets
    // a text input that filters the options as the user types.
    const pickerDropdown = document.createElement('div');
    pickerDropdown.className = 'fixed z-50 hidden bg-white border border-gray-300 rounded-lg shadow-xl overflow-y-auto';
    document.body.appendChild(pickerDropdown);

    let activePicker = null; // { input, rowId, matches, highlighted }

    function closeItemPicker() {
        pickerDropdown.classList.add('hidden');
        pickerDropdown.innerHTML = '';
        activePicker = null;
    }

    function positionPicker(input) {
        const rect = input.getBoundingClientRect();
        const width = Math.max(rect.width, 280);
        let left = rect.left;
        if (left + width > window.innerWidth - 8) left = Math.max(8, window.innerWidth - width - 8);
        pickerDropdown.style.left = left + 'px';
        pickerDropdown.style.width = width + 'px';

        // Flip above the field when there is little room below it.
        const spaceBelow = window.innerHeight - rect.bottom - 8;
        if (spaceBelow < 180 && rect.top > spaceBelow) {
            const height = Math.min(288, Math.max(120, rect.top - 12));
            pickerDropdown.style.maxHeight = height + 'px';
            pickerDropdown.style.top = Math.max(8, rect.top - height - 4) + 'px';
        } else {
            pickerDropdown.style.maxHeight = '18rem';
            pickerDropdown.style.top = (rect.bottom + 4) + 'px';
        }
    }

    function normalizeText(value) {
        return String(value ?? '').toLowerCase();
    }

    function filterOptions(term) {
        const words = normalizeText(term).trim().split(/\s+/).filter(Boolean);
        if (!words.length) return OPTIONS;
        return OPTIONS.filter(o => {
            const hay = normalizeText([o.label, o.category, o.product_id, o.volume, o.type, o.color].join(' '));
            return words.every(w => hay.includes(w));
        });
    }

    function renderPickerList(term, highlight) {
        if (!activePicker) return;
        const matches = filterOptions(term).slice(0, 100);
        activePicker.matches = matches;
        activePicker.highlighted = matches.length ? Math.min(Math.max(highlight || 0, 0), matches.length - 1) : 0;

        pickerDropdown.innerHTML = '';

        if (!matches.length) {
            const empty = document.createElement('div');
            empty.className = 'px-3 py-3 text-sm text-gray-400';
            empty.textContent = 'No matching item';
            pickerDropdown.appendChild(empty);
            return;
        }

        matches.forEach((o, i) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'w-full text-left px-3 py-2 text-sm flex items-center justify-between gap-3 hover:bg-emerald-50'
                + (i === activePicker.highlighted ? ' bg-emerald-50' : '');

            const label = document.createElement('span');
            label.className = 'truncate';
            label.textContent = o.label;
            btn.appendChild(label);

            const avail = document.createElement('span');
            avail.className = 'shrink-0 text-xs ' + (o.available > 0 ? 'text-gray-500' : 'text-red-500');
            avail.textContent = o.available + ' avail';
            btn.appendChild(avail);

            btn.addEventListener('mousedown', (e) => {
                e.preventDefault();
                chooseItem(o.key);
            });
            pickerDropdown.appendChild(btn);
        });

        const current = pickerDropdown.children[activePicker.highlighted];
        if (current) current.scrollIntoView({ block: 'nearest' });
    }

    function openItemPicker(input, rowId, term, preferredKey) {
        // Re-opening the field shows the full list again; typing filters it.
        activePicker = { input, rowId, matches: [], highlighted: 0 };
        positionPicker(input);
        pickerDropdown.classList.remove('hidden');
        renderPickerList(term, 0);
        // Start the keyboard highlight on the item already selected, so
        // pressing Enter does not swap the row to a different product.
        if (preferredKey) {
            const idx = activePicker.matches.findIndex(o => String(o.key) === String(preferredKey));
            if (idx > 0) renderPickerList(term, idx);
        }
    }

    function chooseItem(key) {
        if (!activePicker) return;
        const rowId = activePicker.rowId;
        closeItemPicker();
        setItem(rowId, key);
    }

    function buildItemPicker(row, index, opt) {
        const wrap = document.createElement('div');
        wrap.className = 'relative';

        const input = document.createElement('input');
        input.type = 'text';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.placeholder = 'Type to search item…';
        input.value = opt ? opt.label : '';
        input.className = 'w-full border border-gray-300 rounded-lg text-sm px-2 py-2 pr-7 bg-white focus:ring-2 focus:ring-emerald-500';

        const icon = document.createElement('i');
        icon.className = 'fas fa-search absolute right-2.5 top-1/2 -translate-y-1/2 text-xs text-gray-400 pointer-events-none';

        input.addEventListener('focus', () => openItemPicker(input, row.id, '', row.key));
        input.addEventListener('click', () => {
            if (!activePicker || activePicker.input !== input) openItemPicker(input, row.id, '', row.key);
        });
        input.addEventListener('input', () => {
            if (!activePicker || activePicker.input !== input) {
                openItemPicker(input, row.id, input.value);
            } else {
                positionPicker(input);
                renderPickerList(input.value, 0);
            }
        });
        input.addEventListener('keydown', (e) => {
            if (!activePicker || activePicker.input !== input) {
                if (e.key === 'ArrowDown') {
                    e.preventDefault();
                    openItemPicker(input, row.id, '', row.key);
                }
                return;
            }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                const total = activePicker.matches.length;
                if (!total) return;
                let next = activePicker.highlighted + (e.key === 'ArrowDown' ? 1 : -1);
                if (next < 0) next = total - 1;
                if (next >= total) next = 0;
                renderPickerList(input.value, next);
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (activePicker.matches.length) chooseItem(activePicker.matches[activePicker.highlighted].key);
            } else if (e.key === 'Escape') {
                closeItemPicker();
                input.blur();
            }
        });
        // If the user typed text without picking anything, put the selected
        // item's name back so the row does not look changed.
        input.addEventListener('blur', () => {
            setTimeout(() => {
                const selected = optionBy(row.key);
                input.value = selected ? selected.label : '';
            }, 150);
        });

        wrap.appendChild(input);
        wrap.appendChild(icon);
        return wrap;
    }

    document.addEventListener('mousedown', (e) => {
        if (!activePicker) return;
        if (e.target === activePicker.input || pickerDropdown.contains(e.target)) return;
        closeItemPicker();
    });
    // The dropdown is positioned against the viewport, so keep it aligned
    // while the page (or the table) scrolls.
    window.addEventListener('scroll', () => {
        if (activePicker) positionPicker(activePicker.input);
    }, true);
    window.addEventListener('resize', () => closeItemPicker());

    function onVarietyVolume(id, selectEl) {
        const row = state.rows.find(r => r.id === id);
        if (row) {
            row.volume = selectEl.value;
            row.variant = '';
            row.price = '';
            render();
        }
    }

    function onVarietyVariant(id, selectEl) {
        const row = state.rows.find(r => r.id === id);
        if (row) {
            row.variant = selectEl.value;
            row.price = '';
            render();
        }
    }

    function onVarietyPrice(id, inputEl) {
        const row = state.rows.find(r => r.id === id);
        if (row) {
            row.price = inputEl.value;
        }
    }

    function onQty(id, inputEl) {
        const row = state.rows.find(r => r.id === id);
        if (row) {
            row.qty = inputEl.value;
            updateTotals();
        }
    }

    function updateTotals() {
        const totalQty = document.getElementById('total-qty');
        const submitBtn = document.getElementById('submit-btn');
        const qtyHint = document.getElementById('quantity-hint');

        // Every product that has bottle varieties at this branch must state
        // which volume and variety ships — whatever its category. Products
        // stocked in before variety tracking may state a volume too; once one
        // is picked the variety must follow.
        const needsVariety = (row) => {
            const o = optionBy(row.key);
            if (TYPE !== 'product' || !o) return false;
            const recorded = BOTTLE_VARIETIES[String(o.product_id)] || [];
            // No bottle tracking: only a volume that has stock must be picked.
            if (!TRACKS_VARIETY) return recorded.length > 0 && row.volume === '';
            if (recorded.length) return !row.volume || !row.variant;
            return row.volume !== '' && row.variant === '';
        };

        let total = 0;
        let qtyValid = true;

        state.rows.forEach(row => {
            const opt = optionBy(row.key);
            const available = opt ? opt.available : 0;
            const qty = parseInt(row.qty || '0', 10);
            if (qty > 0) total += qty;
            if (qty < 1 || qty > available) qtyValid = false;
            if (needsVariety(row)) qtyValid = false;
        });

        totalQty.textContent = total.toLocaleString();
        submitBtn.disabled = state.rows.length === 0 || !qtyValid;
        const missingVariety = TYPE === 'product' && state.rows.some(needsVariety);
        qtyHint.textContent = state.rows.length > 0 && !qtyValid
            ? (missingVariety
                ? (TRACKS_VARIETY
                    ? 'Pick the bottle volume and variety for every row that has bottle varieties, and set a valid quantity for every row.'
                    : 'Pick the bottle volume for every row that has volume stock, and set a valid quantity for every row.')
                : 'Set a valid quantity for every row (at least 1 and no more than the available stock).')
            : '';
    }

    function render() {
        const tb = document.getElementById('transfer-items');
        const hint = document.getElementById('empty-hint');

        tb.innerHTML = '';
        hint.style.display = state.rows.length ? 'none' : 'block';

        state.rows.forEach((row, index) => {
            const opt = optionBy(row.key);
            const available = opt ? opt.available : 0;

            const tr = document.createElement('tr');
            tr.className = 'border-t align-top';

            const tdSelect = document.createElement('td');
            tdSelect.className = 'py-3 px-4 min-w-[16rem]';
            tdSelect.appendChild(buildItemPicker(row, index, opt));
            // Hidden fields the controller resolves by type.
            if (opt) {
                (FIELD_NAMES[TYPE] || []).forEach(field => {
                    const hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = `items[${index}][${field}]`;
                    hidden.value = opt[field] ?? '';
                    tr.appendChild(hidden);
                });
            }
            tr.appendChild(tdSelect);

            // Oil fragrance products are bottled in specific volumes/varieties —
            // the exact variety must be picked so the transfer records it.
            if (TYPE === 'product') {
                const tdVariety = document.createElement('td');
                tdVariety.className = 'py-3 px-4';
                // Products with recorded variety stock offer only the bottlings
                // they actually have. Others fall back to every volume this
                // branch may ship, so a volume can still be picked and recorded
                // on the transfer.
                const recordedVolumes = opt ? (BOTTLE_VARIETIES[String(opt.product_id)] || []) : [];
                const trackedVolumes = recordedVolumes.length > 0;
                const offeredVolumes = trackedVolumes ? recordedVolumes : (opt ? BOTTLE_VOLUME_CHOICES : []);
                // Declared here so the fallback list also works without a variety.
                let bucket = null;

                if (opt && offeredVolumes.length) {
                    const volSel = document.createElement('select');
                    volSel.name = `items[${index}][volume]`;
                    volSel.className = 'w-full border border-gray-300 rounded-lg text-sm px-2 py-2 bg-white focus:ring-2 focus:ring-emerald-500 mb-2';
                    volSel.addEventListener('change', () => onVarietyVolume(row.id, volSel));
                    const volBlank = document.createElement('option');
                    volBlank.value = '';
                    volBlank.textContent = 'Select volume…';
                    volSel.appendChild(volBlank);
                    // Tracked products show what the branch actually holds;
                    // untracked ones list the volume on its own.
                    offeredVolumes.forEach(bv => {
                        const op = document.createElement('option');
                        op.value = bv.volume;
                        let text = bv.label;
                        const variants = bv.variants || [];
                        if (trackedVolumes) {
                            if (!TRACKS_VARIETY) {
                                // Complete products: the volume stands alone.
                                text += ' — ' + (bv.available || 0) + ' in stock';
                            } else {
                                const from = variants.reduce((m, v) => (v.price || 0) > 0 && (m === 0 || v.price < m) ? v.price : m, 0);
                                text += ' — ' + variants.reduce((s, v) => s + (v.available || 0), 0) + ' in stock' + (from > 0 ? ' · from TZS ' + Number(from).toLocaleString() : '');
                            }
                        }
                        op.textContent = text;
                        if (String(bv.volume) === String(row.volume)) op.selected = true;
                        volSel.appendChild(op);
                    });
                    tdVariety.appendChild(volSel);

                    // The volume alone is the whole choice when the branch has no
                    // bottle tracking, so no variety and no variety price follow.
                    if (row.volume && TRACKS_VARIETY) {
                        const varSel = document.createElement('select');
                        varSel.name = `items[${index}][variant]`;
                        varSel.className = 'w-full border border-gray-300 rounded-lg text-sm px-2 py-2 bg-white focus:ring-2 focus:ring-emerald-500';
                        varSel.addEventListener('change', () => onVarietyVariant(row.id, varSel));
                        const varBlank = document.createElement('option');
                        varBlank.value = '';
                        varBlank.textContent = 'Select variety…';
                        varSel.appendChild(varBlank);
                        bucket = offeredVolumes.find(bv => String(bv.volume) === String(row.volume));
                        // Tracked varieties show their stock; untracked ones
                        // list the variety name only.
                        ((bucket && bucket.variants) || []).forEach(v => {
                            const op = document.createElement('option');
                            op.value = v.key;
                            op.textContent = v.label
                                + (typeof v.available === 'number' ? ' — ' + v.available + ' in stock' : '')
                                + ((v.price || 0) > 0 ? ' · TZS ' + Number(v.price).toLocaleString() : '');
                            if (String(v.key) === String(row.variant)) op.selected = true;
                            varSel.appendChild(op);
                        });
                        tdVariety.appendChild(varSel);

                        // Per-variety selling price (50ml ≠ 30ml). Left empty,
                        // the variety's recorded price travels with the item.
                        const priceInput = document.createElement('input');
                        priceInput.type = 'number';
                        priceInput.name = `items[${index}][variety_price]`;
                        priceInput.min = '0';
                        priceInput.step = '0.01';
                        priceInput.value = row.price;
                        priceInput.placeholder = 'Price (TZS)';
                        const defVariant = ((bucket && bucket.variants) || []).find(v => String(v.key) === String(row.variant));
                        if (defVariant && (defVariant.price || 0) > 0) {
                            priceInput.placeholder = 'Price (default ' + Number(defVariant.price).toLocaleString() + ')';
                        }
                        priceInput.addEventListener('input', () => onVarietyPrice(row.id, priceInput));
                        tdVariety.appendChild(priceInput);
                    }
                }
                tr.appendChild(tdVariety);
            }

            const tdAvail = document.createElement('td');
            tdAvail.className = 'py-3 px-4 text-sm text-gray-500';
            tdAvail.textContent = opt ? (available + ' available') : '—';
            if (opt && available === 0) tdAvail.className += ' text-red-500 font-medium';
            tr.appendChild(tdAvail);

            const tdQty = document.createElement('td');
            tdQty.className = 'py-3 px-4 text-right';
            const qtyInput = document.createElement('input');
            qtyInput.type = 'number';
            qtyInput.name = `items[${index}][quantity]`;
            qtyInput.min = '1';
            qtyInput.max = opt ? available : 99999;
            qtyInput.value = row.qty;
            qtyInput.placeholder = 'Qty';
            qtyInput.className = 'w-24 text-right border border-gray-300 rounded-lg text-sm px-2 py-2 focus:ring-2 focus:ring-emerald-500';
            qtyInput.addEventListener('input', () => onQty(row.id, qtyInput));
            tdQty.appendChild(qtyInput);
            tr.appendChild(tdQty);

            const tdRemove = document.createElement('td');
            tdRemove.className = 'py-3 px-2 text-center';
            const rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'text-red-500 hover:text-red-700 text-sm';
            rm.innerHTML = '<i class="fas fa-trash-alt"></i>';
            rm.addEventListener('click', () => removeRow(row.id));
            tdRemove.appendChild(rm);
            tr.appendChild(tdRemove);

            tb.appendChild(tr);
        });

        updateTotals();
    }

    // Restore rows after a validation error so the user's entries survive.
    (function initFromOld () {
        const items = OLD_ITEMS || [];
        if (Array.isArray(items) && items.length) {
            items.forEach(it => {
                // Each transfer type encodes its select key differently.
                let key = '';
                if (TYPE === 'product') {
                    key = String(it.product_id ?? '');
                } else if (TYPE === 'bottle') {
                    key = (it.volume ?? '') + '|' + (it.variant ?? '');
                } else if (TYPE === 'oil_fragrance') {
                    key = (it.name ?? '') + '|' + (it.volume ?? '');
                } else {
                    key = (it.type ?? '') + '|' + (it.color ?? '');
                }
                state.rows.push({
                    id: state.nextId++,
                    key: key,
                    // Bottle variety only applies to product rows for oil
                    // fragrance; other types submit their own volume field.
                    volume: TYPE === 'product' ? String(it.volume ?? '') : '',
                    variant: TYPE === 'product' ? String(it.variant ?? '') : '',
                    price: TYPE === 'product' ? String(it.variety_price ?? '') : '',
                    qty: String(it.quantity ?? ''),
                });
            });
        } else if (OPTIONS.length) {
            addRow();
        }
    })();
    document.addEventListener('DOMContentLoaded', render);
</script>
@endif
@endpush