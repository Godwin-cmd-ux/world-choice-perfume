@extends('stock-manager.layouts.app')
@section('title', 'Edit Product')
@section('header', 'Edit: ' . $product->name)

@section('content')
<div class="max-w-2xl mx-auto">
    <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
        <form method="POST" action="{{ route('stock-manager.products.update', $product->id) }}" enctype="multipart/form-data">
            @csrf @method('PUT')

            <div class="space-y-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Product Name *</label>
                    <input type="text" name="name" value="{{ old('name', $product->name) }}" required
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                    <textarea name="description" rows="3"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">{{ old('description', $product->description) }}</textarea>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Brand <span class="text-gray-400 font-normal">(optional)</span></label>
                    <select name="brand"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 @error('brand') border-red-500 @enderror">
                        <option value="">No brand</option>
                        @foreach($brands as $brandName)
                            <option value="{{ $brandName }}" {{ old('brand', $product->brand) === $brandName ? 'selected' : '' }}>{{ $brandName }}</option>
                        @endforeach
                    </select>
                    <p class="text-[11px] text-gray-400 mt-1">Limited to brands registered by the graphic designer. If your brand is missing, ask the graphic designer to add it.</p>
                    @error('brand') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2">Category *</label>
                    <div class="grid grid-cols-2 gap-3">
                        <label class="flex items-center gap-3 p-4 border-2 rounded-lg cursor-pointer transition-all {{ old('category', $product->category) === 'Oil Fragrance' ? 'border-emerald-500 bg-emerald-50' : 'border-gray-200 hover:border-gray-300' }}">
                            <input type="radio" name="category" value="Oil Fragrance" {{ old('category', $product->category) === 'Oil Fragrance' ? 'checked' : '' }} required
                                class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 category-radio">
                            <div>
                                <p class="text-sm font-medium text-gray-700">Oil Fragrance</p>
                                <p class="text-[11px] text-gray-400">Custom oil-based fragrances</p>
                            </div>
                        </label>
                        <label class="flex items-center gap-3 p-4 border-2 rounded-lg cursor-pointer transition-all {{ old('category', $product->category) === 'Brand Perfume' ? 'border-emerald-500 bg-emerald-50' : 'border-gray-200 hover:border-gray-300' }}">
                            <input type="radio" name="category" value="Brand Perfume" {{ old('category', $product->category) === 'Brand Perfume' ? 'checked' : '' }} required
                                class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 category-radio">
                            <div>
                                <p class="text-sm font-medium text-gray-700">Brand Perfume</p>
                                <p class="text-[11px] text-gray-400">Branded perfume products</p>
                            </div>
                        </label>
                        <label class="flex items-center gap-3 p-4 border-2 rounded-lg cursor-pointer transition-all {{ old('category', $product->category) === 'Topwear' ? 'border-emerald-500 bg-emerald-50' : 'border-gray-200 hover:border-gray-300' }}">
                            <input type="radio" name="category" value="Topwear" {{ old('category', $product->category) === 'Topwear' ? 'checked' : '' }} required
                                class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 category-radio">
                            <div>
                                <p class="text-sm font-medium text-gray-700">Topwear</p>
                                <p class="text-[11px] text-gray-400">Topwear products</p>
                            </div>
                        </label>
                        <label class="flex items-center gap-3 p-4 border-2 rounded-lg cursor-pointer transition-all {{ old('category', $product->category) === 'Accessories' ? 'border-emerald-500 bg-emerald-50' : 'border-gray-200 hover:border-gray-300' }}">
                            <input type="radio" name="category" value="Accessories" {{ old('category', $product->category) === 'Accessories' ? 'checked' : '' }} required
                                class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 category-radio">
                            <div>
                                <p class="text-sm font-medium text-gray-700">Accessories</p>
                                <p class="text-[11px] text-gray-400">Accessory products</p>
                            </div>
                        </label>
                    </div>
                    @error('category') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Selling Price (TZS)</label>
                        <input type="number" name="selling_price" value="{{ old('selling_price', $productCost['selling_price'] ?? '') }}" min="0" step="0.01"
                            class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 @error('selling_price') border-red-500 @enderror">
                        <p class="text-[11px] text-gray-400 mt-1">Part of the product's centralized information.</p>
                        @error('selling_price') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                    </div>

                    @if($canManageUnitCosts ?? false)
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Unit Cost (TZS)</label>
                            <input type="number" name="unit_cost" value="{{ old('unit_cost', $productCost['unit_cost'] ?? '') }}" min="0" step="0.01"
                                class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 @error('unit_cost') border-red-500 @enderror">
                            <p class="text-[11px] text-gray-400 mt-1">Confidential. Shown only to HQ Mikocheni and the Super Administrator.</p>
                            @error('unit_cost') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                        </div>
                    @else
                        <div class="rounded-lg bg-gray-50 border border-gray-200 px-4 py-3">
                            <p class="text-xs font-medium text-gray-600"><i class="fas fa-lock mr-1"></i>Unit cost</p>
                            <p class="text-[11px] text-gray-500 mt-1">Managed by HQ Mikocheni and not visible to this branch.</p>
                        </div>
                    @endif
                </div>

                <div id="fundamental-ingredient-wrap">
                    <label class="block text-sm font-medium text-gray-700 mb-1">Fundamental Ingredient</label>
                    <select id="fundamental-ingredient" name="fundamental_ingredient"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500 @error('fundamental_ingredient') border-red-500 @enderror">
                        <option value="">Select an ingredient</option>
                        @foreach(['Floral', 'Fresh/Citrus', 'Wood', 'Amber/Spicy', 'Fruity', 'Oud', 'Gourmand', 'Aromatic'] as $ingredient)
                            <option value="{{ $ingredient }}" {{ old('fundamental_ingredient', $product->fundamental_ingredient ?? '') === $ingredient ? 'selected' : '' }}>{{ $ingredient }}</option>
                        @endforeach
                    </select>
                    <p class="text-[11px] text-gray-400 mt-1">The dominant scent family — lets customers filter perfumes on the shop.</p>
                    @error('fundamental_ingredient') <p class="text-red-500 text-xs mt-1">{{ $message }}</p> @enderror
                </div>

                <label class="flex items-center gap-2">
                    <input type="checkbox" name="is_active" value="1" {{ $product->is_active ? 'checked' : '' }} class="rounded text-emerald-600 focus:ring-emerald-500">
                    <span class="text-sm text-gray-700">Active</span>
                </label>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Add More Images</label>
                    <input type="file" name="images[]" multiple accept="image/*"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-emerald-500 focus:border-emerald-500">
                    <p class="text-[11px] text-gray-400 mt-1">Max 50MB each.</p>
                </div>
            </div>

            <div class="flex gap-3 mt-6">
                <a href="{{ route('stock-manager.products.index') }}"
                    class="px-6 py-2.5 border border-gray-300 rounded-lg text-gray-600 hover:bg-gray-50 text-sm font-medium">Cancel</a>
                <button type="submit"
                    class="px-6 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-sm font-medium">
                    <i class="fas fa-save mr-1"></i> Update Product
                </button>
            </div>
        </form>

        <div class="mt-6 pt-6 border-t border-gray-200">
            <label class="block text-sm font-medium text-gray-700 mb-2">Current Images</label>
            <div class="flex gap-2 flex-wrap">
                @foreach($product->images as $img)
                    <div class="relative">
                        <img src="{{ $img->image_url }}" class="w-20 h-20 rounded object-cover border border-gray-200">
                        <form action="{{ route('stock-manager.products.remove-image', $img->id) }}" method="POST" class="absolute -top-1 -right-1">
                            @csrf @method('DELETE')
                            <button type="submit" style="background-color: #F89A1E;" class="w-5 h-5 text-white rounded-full text-xs hover:opacity-90" title="Remove this image">
                                <i class="fas fa-times"></i>
                            </button>
                        </form>
                    </div>
                @endforeach
                @if($product->images->isEmpty())
                    <p class="text-sm text-gray-400">No images uploaded.</p>
                @endif
            </div>
        </div>
    </div>
</div>
@push('scripts')
<script>
    // Hide Fundamental Ingredient when Topwear or Accessories is selected.
    (function () {
        const wrap = document.getElementById('fundamental-ingredient-wrap');
        const select = document.getElementById('fundamental-ingredient');
        const radios = document.querySelectorAll('.category-radio');
        if (!wrap || !select || !radios.length) return;

        function syncFundamentalIngredient() {
            const checked = document.querySelector('.category-radio:checked');
            const value = checked ? checked.value : '';
            const hide = value === 'Topwear' || value === 'Accessories';
            wrap.style.display = hide ? 'none' : '';
            select.disabled = hide;
            if (hide) select.value = '';
        }

        radios.forEach(r => r.addEventListener('change', syncFundamentalIngredient));
        syncFundamentalIngredient();
    })();
</script>
@endpush
@endsection
