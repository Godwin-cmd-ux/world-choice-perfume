@extends('stock-manager.layouts.app')
@section('title', 'Add Product Stock')
@section('header', 'Add Product Stock')

@section('content')
<div class="max-w-2xl mx-auto">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <form method="POST" action="{{ route('stock-manager.product-stock-entry.store') }}">
            @csrf

            @if ($errors->any())
                <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 border border-red-200">
                    <ul class="list-disc list-inside text-sm text-red-600 space-y-1">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Category *</label>
                <select name="category" id="category-select" onchange="onCategoryChange()"
                    class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                    <option value="">Select Category First</option>
                    {{-- The category is preselected when arriving from the low-stock
                         list, so the product below resolves without a second choice. --}}
                    <option value="Oil Fragrance" {{ old('category', $preselectCategory ?? null) == 'Oil Fragrance' ? 'selected' : '' }}>Oil Fragrance</option>
                    <option value="Pure Oil" {{ old('category', $preselectCategory ?? null) == 'Pure Oil' ? 'selected' : '' }}>Pure Oil</option>
                    <option value="Brand Perfume" {{ old('category', $preselectCategory ?? null) == 'Brand Perfume' ? 'selected' : '' }}>Brand Perfume</option>
                    <option value="Measured Brand perfume" {{ old('category', $preselectCategory ?? null) == 'Measured Brand perfume' ? 'selected' : '' }}>Measured Brand perfume</option>
                    <option value="Topwear" {{ old('category', $preselectCategory ?? null) == 'Topwear' ? 'selected' : '' }}>Topwear</option>
                    <option value="Accessories" {{ old('category', $preselectCategory ?? null) == 'Accessories' ? 'selected' : '' }}>Accessories</option>
                </select>
                <p class="text-[11px] text-gray-400 mt-1">
                    <i class="fas fa-info-circle mr-1"></i>Choose a category first — only its products are searchable below.
                </p>
            </div>

            <div class="mb-4 relative" data-product-picker>
                @php
                    $selectedProductId = old('product_id', $preselectProductId ?? '');
                    $selectedProductLabel = '';
                    foreach ($products as $productOption) {
                        if ((string) $productOption->id === (string) $selectedProductId) {
                            $selectedProductLabel = $productOption->name . ' — ' . $productOption->brand;
                            break;
                        }
                    }
                @endphp
                <label class="block text-sm font-medium text-gray-700 mb-1">Product *</label>
                <input type="hidden" name="product_id" id="product_id" value="{{ $selectedProductId }}">
                <input type="text" id="product_search" value="{{ $selectedProductLabel }}"
                    placeholder="Type a product name or brand…" autocomplete="off" required
                    class="w-full px-4 py-2.5 pr-10 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500"
                    oninput="onProductSearch()" onfocus="renderProductSuggestions()" onkeydown="onProductSearchKey(event)">
                <i class="fas fa-search absolute right-3 top-9 text-gray-400 text-sm pointer-events-none"></i>
                <div id="product_suggestions"
                    class="hidden absolute z-20 mt-1 w-full bg-white border border-gray-200 rounded-lg shadow-lg overflow-hidden">
                    <ul id="product_suggestions_list" class="max-h-64 overflow-y-auto py-1"></ul>
                </div>
                <p class="text-[11px] text-gray-400 mt-1">
                    <i class="fas fa-info-circle mr-1"></i>Type to search — spaces are allowed. Pick the resembling product from the suggestions.
                </p>
                <div id="product-selling-price-display" class="hidden mt-2 px-3 py-2 rounded-lg bg-emerald-50 border border-emerald-200 text-sm text-emerald-800">
                    <i class="fas fa-tag mr-1"></i>Product selling price: <strong id="product-selling-price-value">-</strong>
                </div>
            </div>

            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1">Date Received *</label>
                <input type="date" name="date_received" required value="{{ old('date_received', date('Y-m-d')) }}"
                    class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
            </div>

            <div class="mb-3" data-lines-header>
                <label class="block text-sm font-medium text-gray-700">Item Lines *</label>
                <p class="text-[11px] text-gray-400">Record the same product in another volume or quantity — one line per volume.</p>
            </div>

            @if(isset($bottleVariantsBranchName))
                <p class="mb-3 px-3 py-2 rounded-lg bg-amber-50 border border-amber-200 text-[11px] text-amber-700">
                    <i class="fas fa-truck mr-1"></i>Bottle availability comes from the <strong>{{ $bottleVariantsBranchName }}</strong> bottle stock — every oil fragrance line is out-stocked from that stock.
                </p>
            @endif

            <div id="item-lines"></div>

            {{-- The add button sits after the last item line, not above it. --}}
            <div class="mt-1" data-lines-footer>
                <button type="button" onclick="addItemLine()"
                    class="border border-emerald-600 text-emerald-700 hover:bg-emerald-50 px-3 py-1.5 rounded-lg text-xs font-medium">
                    <i class="fas fa-plus mr-1"></i>Add Item Line
                </button>
            </div>

            <div class="flex gap-3 mt-6">
                <button type="submit" style="background-color: #F89A1E;" class="hover:opacity-90 text-white px-6 py-2.5 rounded-lg text-sm font-medium">
                    <i class="fas fa-save mr-1"></i> Save Entry
                </button>
                <a href="{{ route('stock-manager.product-stock') }}" class="bg-gray-200 hover:bg-gray-300 text-gray-700 px-6 py-2.5 rounded-lg text-sm font-medium">
                    Cancel
                </a>
            </div>
        </form>
    </div>
</div>

{{-- One item line: the quantity, its bottle volume/variety and its own price.
     Cloned for every "Add Item Line" and for each line restored after a
     validation error. --}}
<template id="item-line-template">
    <div class="item-line border border-gray-200 rounded-lg p-4 mb-4" data-item-line>
        <div class="flex items-center justify-between mb-3" data-line-heading>
            <span class="text-[11px] font-semibold uppercase tracking-wide text-gray-500">Item Line <span data-line-number>1</span></span>
            <button type="button" class="remove-item-line hidden text-xs font-medium text-red-600 hover:text-red-700" onclick="removeItemLine(this)">
                <i class="fas fa-times mr-1"></i>Remove
            </button>
        </div>

        <div class="bottle-volume-field mb-4 hidden">
            <label class="block text-sm font-medium text-gray-700 mb-1">Bottle Volume (ml) *</label>
            <select name="items[__INDEX__][bottle_volume]" data-field="bottle_volume"
                class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                <option value="">Select Bottle Volume</option>
                <option value="6" data-cat="oil">6ml</option>
                <option value="10" data-cat="measured">10ml</option>
                <option value="12" data-cat="oil">12ml</option>
                <option value="30" data-cat="oil">30ml</option>
                <option value="50" data-cat="oil">50ml</option>
                <option value="100" data-cat="oil">100ml</option>
            </select>
            <p class="text-[11px] text-gray-400 mt-1">
                <i class="fas fa-info-circle mr-1"></i>Selected volume bottles will be auto-outstocked by the quantity entered on this line.
            </p>
        </div>

        <div class="mb-4">
            <label class="block text-sm font-medium text-gray-700 mb-1">Quantity *</label>
            <input type="number" name="items[__INDEX__][quantity]" data-field="quantity" required min="1"
                class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
        </div>

        <div class="bottle-variant-field mb-4 hidden">
            <label class="block text-sm font-medium text-gray-700 mb-1">Bottle Variety *</label>
            <select name="items[__INDEX__][bottle_variant]" data-field="bottle_variant"
                class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                <option value="">Select Variety</option>
            </select>
            <p class="text-[11px] text-gray-400 mt-1">
                <i class="fas fa-info-circle mr-1"></i>The quantity is deducted from the exact variety picked (box / logo / color).
            </p>
        </div>

        {{-- Price is asked last on purpose: for oil fragrance it is the
             price OF the volume and variety chosen on this line, not a price
             for the product on its own. --}}
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Selling Price (TZS) *</label>
            <input type="number" name="items[__INDEX__][selling_price]" data-field="selling_price" required min="0" step="0.01"
                class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
            <p class="variety-price-hint hidden text-[11px] text-emerald-700 mt-1">
                <i class="fas fa-tag mr-1"></i>This is the selling price of the <strong>specific volume and variety</strong> picked on this line (e.g. 50ml sells differently from 30ml).
            </p>
        </div>
    </div>
</template>

@push('styles')
<style>
    /* Each item line carries its own accent so adjacent lines are easy to tell
       apart without changing what the line means. */
    .item-line.line-tone-0 { border-left: 4px solid #10b981; background: #f0fdf4; }
    .item-line.line-tone-1 { border-left: 4px solid #3b82f6; background: #eff6ff; }
    .item-line.line-tone-2 { border-left: 4px solid #f59e0b; background: #fffbeb; }
    .item-line.line-tone-3 { border-left: 4px solid #8b5cf6; background: #f5f3ff; }
</style>
@endpush

@push('scripts')
<script>
const allProducts = @json($products ?? []);
const bottleVariants = @json($bottleVariants ?? []);
const oldItems = @json(array_values((array) old('items', [])));
const VARIANT_LABELS = {
    box_logo: 'With Box · With Logo',
    box_logo_yellow: 'With Box · With Logo · Yellow',
    box_logo_black: 'With Box · With Logo · Black',
    box_nologo_black: 'With Box · No Logo · Black',
    box_nologo_white: 'With Box · No Logo · White',
    no_box: 'Without Box',
    plain: 'Plain (no details)',
    plastic: '100ml (Plastic)'
};
const DETAIL_VOLUMES = ['30', '50', '100'];
const VARIANT_KEYS = ['box_logo', 'box_logo_yellow', 'box_logo_black', 'box_nologo_black', 'box_nologo_white', 'no_box', 'plain'];

let lineCounter = 0;

function currentCategory() {
    return document.getElementById('category-select').value;
}

function isMeasuredBrandPerfume() {
    return currentCategory() === 'Measured Brand perfume';
}

// Several item lines are only meaningful for oil fragrance (and pure oil),
// where the same product is bottled in different volumes. Brand perfume and
// Measured Brand perfume stay on one line.
function isOilFragrance() {
    return currentCategory() === 'Oil Fragrance' || currentCategory() === 'Pure Oil';
}

function supportsMultipleLines() {
    return isOilFragrance();
}

function usesBottleVolume() {
    return isOilFragrance() || isMeasuredBrandPerfume();
}

function onCategoryChange() {
    document.getElementById('product_id').value = '';
    document.getElementById('product_search').value = '';
    hideProductSuggestions();
    updateProductSellingPriceDisplay();

    if (!isOilFragrance()) {
        collapseToSingleLine();
    } else {
        document.querySelectorAll('#item-lines [data-item-line] [data-field="selling_price"]').forEach(function (input) {
            input.value = '';
        });
    }

    document.querySelectorAll('#item-lines [data-item-line]').forEach(function (line) {
        toggleBottleVolume(line);
    });

    updateItemLineControls();
}

function hideProductSuggestions() {
    const box = document.getElementById('product_suggestions');
    if (box) {
        box.classList.add('hidden');
    }
}

function matchingProducts() {
    const category = currentCategory();
    if (!category) {
        return [];
    }

    // Spaces are kept as separate search terms, so "reef 33" finds
    // "Reef 33" just as easily as a single word does.
    const terms = (document.getElementById('product_search').value || '')
        .toLowerCase()
        .split(/\s+/)
        .filter(Boolean);

    return (allProducts || []).filter(function (p) {
        const pc = p.category || '';
        // Measured Brand perfume bottles Brand Perfume products; Pure Oil uses
        // oil fragrance products (or a product saved as Pure Oil).
        const matches = category === 'Measured Brand perfume' ? pc === 'Brand Perfume'
            : category === 'Pure Oil' ? (pc === 'Pure Oil' || pc === 'Oil Fragrance')
            : pc === category;
        if (!matches) {
            return false;
        }
        const haystack = ((p.name || '') + ' ' + (p.brand || '')).toLowerCase();
        return terms.every(function (term) { return haystack.indexOf(term) !== -1; });
    }).slice(0, 10);
}

function renderProductSuggestions() {
    const list = document.getElementById('product_suggestions_list');
    const box = document.getElementById('product_suggestions');
    if (!list || !box) {
        return;
    }

    list.innerHTML = '';

    if (!currentCategory()) {
        const li = document.createElement('li');
        li.innerHTML = '<p class="px-4 py-2 text-xs text-gray-400">Choose a category first to see products.</p>';
        list.appendChild(li);
        box.classList.remove('hidden');
        return;
    }

    const matches = matchingProducts();
    if (!matches.length) {
        const li = document.createElement('li');
        li.innerHTML = '<p class="px-4 py-2 text-xs text-gray-400">No resembling product found.</p>';
        list.appendChild(li);
        box.classList.remove('hidden');
        return;
    }

    matches.forEach(function (p) {
        const label = p.name + ' — ' + p.brand;
        const li = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-emerald-50 hover:text-emerald-800';
        button.textContent = label;
        // Keep the input focused until the click is handled, then select.
        button.addEventListener('mousedown', function (event) { event.preventDefault(); });
        button.addEventListener('click', function () { selectProduct(p.id, label); });
        li.appendChild(button);
        list.appendChild(li);
    });

    box.classList.remove('hidden');
}

function selectProduct(productId, label) {
    document.getElementById('product_id').value = productId;
    document.getElementById('product_search').value = label;
    hideProductSuggestions();
    onProductChange();
}

function onProductSearch() {
    // A new search invalidates the previous pick until a suggestion is chosen.
    document.getElementById('product_id').value = '';
    updateProductSellingPriceDisplay();
    renderProductSuggestions();
}

function onProductSearchKey(event) {
    if (event.key === 'Escape') {
        hideProductSuggestions();
        return;
    }
    if (event.key === 'Enter') {
        const first = document.querySelector('#product_suggestions_list button');
        if (first) {
            event.preventDefault();
            first.click();
        }
    }
}

function selectedProduct() {
    const id = String(document.getElementById('product_id').value || '');
    if (!id) return null;
    return (allProducts || []).find(function (p) { return String(p.id) === id; }) || null;
}

function formatTzs(value) {
    const num = Number(value);
    if (!isFinite(num)) return '';
    return 'TZS ' + num.toLocaleString('en-US');
}

function shouldUseProductSellingPrice() {
    return currentCategory() !== '' && !isOilFragrance();
}

function updateProductSellingPriceDisplay() {
    const display = document.getElementById('product-selling-price-display');
    const valueEl = document.getElementById('product-selling-price-value');
    if (!display || !valueEl) return;

    const product = selectedProduct();
    if (!product || !shouldUseProductSellingPrice()) {
        display.classList.add('hidden');
        valueEl.textContent = '-';
        return;
    }

    const price = product.selling_price;
    if (price === null || price === undefined || price === '') {
        valueEl.textContent = 'Not set';
    } else {
        valueEl.textContent = formatTzs(price);
    }
    display.classList.remove('hidden');
}

function applyProductSellingPriceToLines(force) {
    if (!shouldUseProductSellingPrice()) {
        return;
    }
    const product = selectedProduct();
    if (!product || product.selling_price === null || product.selling_price === undefined || product.selling_price === '') {
        return;
    }
    document.querySelectorAll('#item-lines [data-item-line]').forEach(function (line) {
        const input = line.querySelector('[data-field="selling_price"]');
        if (!input) return;
        if (force || input.value === '' || input.value === null) {
            input.value = product.selling_price;
        }
    });
}

function onProductChange() {
    updateProductSellingPriceDisplay();
    applyProductSellingPriceToLines(true);
    document.querySelectorAll('#item-lines [data-item-line]').forEach(function (line) {
        toggleBottleVolume(line);
    });
}

function addItemLine(values) {
    values = values || {};

    const template = document.getElementById('item-line-template');
    const wrapper = document.createElement('div');
    wrapper.innerHTML = template.innerHTML.replace(/__INDEX__/g, lineCounter++);
    const line = wrapper.firstElementChild;

    document.getElementById('item-lines').appendChild(line);

    line.querySelector('[data-field="bottle_volume"]').addEventListener('change', function () {
        refreshVariantOptions(line);
    });

    setLineValue(line, 'quantity', values.quantity);
    setLineValue(line, 'bottle_volume', values.bottle_volume);
    setLineValue(line, 'selling_price', values.selling_price);

    if (shouldUseProductSellingPrice() && (values.selling_price === undefined || values.selling_price === null || values.selling_price === '')) {
        const product = selectedProduct();
        if (product && product.selling_price !== null && product.selling_price !== undefined && product.selling_price !== '') {
            setLineValue(line, 'selling_price', product.selling_price);
        }
    }

    toggleBottleVolume(line, values.bottle_variant || '');
    renumberLines();
    updateItemLineControls();

    return line;
}

function setLineValue(line, field, value) {
    if (value === null || value === undefined) {
        return;
    }
    const input = line.querySelector('[data-field="' + field + '"]');
    if (input) {
        input.value = value;
    }
}

function removeItemLine(button) {
    const line = button.closest('[data-item-line]');
    if (!line) {
        return;
    }
    line.remove();

    if (!document.querySelector('#item-lines [data-item-line]')) {
        addItemLine();
    }

    renumberLines();
}

// The add-line button and the per-line label belong to the multi-line entry,
// so both disappear for brand perfume.
function updateItemLineControls() {
    const linesHeader = document.querySelector('[data-lines-header]');
    const linesFooter = document.querySelector('[data-lines-footer]');
    if (linesHeader) {
        linesHeader.classList.toggle('hidden', !isOilFragrance());
    }
    if (linesFooter) {
        linesFooter.classList.toggle('hidden', !isOilFragrance());
    }

    document.querySelectorAll('#item-lines [data-item-line]').forEach(function (line) {
        const heading = line.querySelector('[data-line-heading]');
        if (heading) {
            heading.classList.toggle('hidden', !isOilFragrance());
        }
    });
}

function collapseToSingleLine() {
    document.querySelectorAll('#item-lines [data-item-line]').forEach(function (line, i) {
        if (i > 0) {
            line.remove();
        }
    });

    renumberLines();
}

function renumberLines() {
    const lines = document.querySelectorAll('#item-lines [data-item-line]');
    lines.forEach(function (line, i) {
        const label = line.querySelector('[data-line-number]');
        if (label) {
            label.textContent = i + 1;
        }
        const remove = line.querySelector('.remove-item-line');
        if (remove) {
            remove.classList.toggle('hidden', lines.length === 1);
        }

        // Cycle a small set of accents so neighbouring lines look different.
        line.classList.remove('line-tone-0', 'line-tone-1', 'line-tone-2', 'line-tone-3');
        line.classList.add('line-tone-' + (i % 4));
    });
}

function syncBottleVolumeOptions(line) {
    const volumeSelect = line.querySelector('[data-field="bottle_volume"]');
    const cat = currentCategory();
    Array.from(volumeSelect.options).forEach(function (opt) {
        if (!opt.value) return;
        const optCat = opt.getAttribute('data-cat');
        const show = ((cat === 'Oil Fragrance' || cat === 'Pure Oil') && optCat === 'oil') || (cat === 'Measured Brand perfume' && optCat === 'measured');
        opt.hidden = !show;
        opt.disabled = !show;
    });
}

function applyMeasuredBrandCost(line) {
    // Measured Brand perfume uses its own unit cost entered by the stock manager.
    return;
}

function toggleBottleVolume(line, preselectVariant) {
    const volumeField = line.querySelector('.bottle-volume-field');
    const volumeSelect = line.querySelector('[data-field="bottle_volume"]');
    const priceHint = line.querySelector('.variety-price-hint');

    syncBottleVolumeOptions(line);

    if (isOilFragrance()) {
        volumeField.classList.remove('hidden');
        volumeSelect.setAttribute('required', 'required');
        volumeSelect.disabled = false;
        if (volumeSelect.value === '10') volumeSelect.value = '';
        if (priceHint) priceHint.classList.remove('hidden');
    } else if (isMeasuredBrandPerfume()) {
        volumeField.classList.remove('hidden');
        volumeSelect.setAttribute('required', 'required');
        volumeSelect.value = '10';
        volumeSelect.disabled = false;
        if (priceHint) {
            priceHint.innerHTML = '<i class="fas fa-tag mr-1"></i>This is the selling price for the <strong>10ml measured bottle</strong>.';
            priceHint.classList.remove('hidden');
        }
        hideVariantField(line);
    } else {
        if (priceHint) {
            priceHint.innerHTML = '<i class="fas fa-tag mr-1"></i>This is the selling price of the <strong>specific volume and variety</strong> picked on this line (e.g. 50ml sells differently from 30ml).';
            priceHint.classList.add('hidden');
        }
        volumeField.classList.add('hidden');
        volumeSelect.removeAttribute('required');
        volumeSelect.disabled = false;
        volumeSelect.value = '';
        hideVariantField(line);
        if (costInput) costInput.readOnly = false;
    }

    refreshVariantOptions(line, preselectVariant || '');
}

function refreshVariantOptions(line, preselectVariant) {
    const volume = line.querySelector('[data-field="bottle_volume"]').value;
    const variantField = line.querySelector('.bottle-variant-field');
    const variantSelect = line.querySelector('[data-field="bottle_variant"]');

    if (!isOilFragrance() || !volume) {
        hideVariantField(line);
        return;
    }

    variantSelect.innerHTML = '<option value="">Select Variety</option>';

    if (!DETAIL_VOLUMES.includes(volume)) {
        // 6ml / 12ml bottles have no box/logo details — recorded as plain.
        variantSelect.innerHTML = '<option value="plain">Plain (no details)</option>';
        hideVariantField(line);
        return;
    }

    const buckets = bottleVariants[volume] || {};
    // Extra buckets the branch has (e.g. 100ml Plastic at Kinondoni and Dodoma)
    // sit after the standard list.
    const keys = VARIANT_KEYS.slice();
    Object.keys(buckets).forEach(function (key) {
        if (!keys.includes(key)) {
            keys.push(key);
        }
    });
    keys.forEach(function (key) {
        const opt = document.createElement('option');
        opt.value = key;
        opt.textContent = (VARIANT_LABELS[key] || key) + ' — ' + (buckets[key] || 0) + ' in stock';
        variantSelect.appendChild(opt);
    });

    variantField.classList.remove('hidden');
    variantSelect.setAttribute('required', 'required');

    if (preselectVariant) {
        variantSelect.value = preselectVariant;
    }
}

function hideVariantField(line) {
    const variantField = line.querySelector('.bottle-variant-field');
    const variantSelect = line.querySelector('[data-field="bottle_variant"]');
    if (variantField) variantField.classList.add('hidden');
    if (variantSelect) variantSelect.removeAttribute('required');
}

// Restore the previously submitted product and item lines after a validation
// error, then keep the suggestion list tied to the category/product picker.
(function init () {
    const productId = String(@json(old('product_id', $preselectProductId ?? null)) || '');
    if (productId) {
        document.getElementById('product_id').value = productId;
        const picked = (allProducts || []).find(function (p) { return String(p.id) === productId; });
        if (picked) {
            document.getElementById('product_search').value = picked.name + ' - ' + picked.brand;
        }
    }
    updateProductSellingPriceDisplay();

    document.addEventListener('click', function (event) {
        if (!event.target.closest('[data-product-picker]')) {
            hideProductSuggestions();
        }
    });

    if (Array.isArray(oldItems) && oldItems.length) {
        oldItems.forEach(function (item) {
            addItemLine(item);
        });
    } else {
        addItemLine();
    }

    if (!isOilFragrance()) {
        collapseToSingleLine();
    }

    updateItemLineControls();
})();
</script>
@endpush
@endsection
