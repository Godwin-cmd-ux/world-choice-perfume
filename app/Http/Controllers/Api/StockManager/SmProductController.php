<?php

namespace App\Http\Controllers\Api\StockManager;

use App\Http\Controllers\Api\StockManager\SmBaseController;
use App\Services\AuditService;
use App\Services\CloudinaryService;
use App\Services\ProductCostService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * JSON twin of the website's Stock Manager Product Management screens
 * (the catalogue itself, not the branch's stock rows).
 */
class SmProductController extends SmBaseController
{
    public const FUNDAMENTAL_INGREDIENTS = [
        'Floral', 'Fresh/Citrus', 'Wood', 'Amber/Spicy', 'Fruity', 'Oud', 'Gourmand', 'Aromatic',
    ];

    /** All brand names registered by the graphic designer. */
    private function registeredBrandNames(): array
    {
        return collect($this->supabase->query('brands', [
            'select' => 'name',
            'order' => 'name.asc',
        ]))->pluck('name')->all();
    }

    public function index(Request $request)
    {
        $params = [
            'select' => '*, images:product_images(*)',
            'order' => 'created_at.desc',
        ];

        if (! $request->boolean('include_inactive')) {
            $params['is_active'] = 'eq.true';
        }

        $products = $this->supabase->query('products', $params);

        if ($request->query('search')) {
            $search = strtolower((string) $request->query('search'));
            $products = array_filter($products, function ($p) use ($search) {
                return str_contains(strtolower($p['name'] ?? ''), $search)
                    || str_contains(strtolower($p['brand'] ?? ''), $search)
                    || str_contains(strtolower($p['category'] ?? ''), $search)
                    || str_contains(strtolower($p['fundamental_ingredient'] ?? ''), $search);
            });
        }

        $canManageUnitCosts = ProductCostService::canManageUnitCosts($this->user($request));
        $products = array_values($products);
        $costs = (new ProductCostService($this->supabase))->forProducts(array_map(fn ($p) => (int) ($p['id'] ?? 0), $products));

        foreach ($products as &$product) {
            // Legacy columns on the products table are never the source of
            // truth, and unit cost must not leave the HQ/Super Admin audience.
            unset($product['unit_cost'], $product['costing_volume']);
            $cost = $costs[(int) ($product['id'] ?? 0)] ?? [];
            $product['selling_price'] = isset($cost['selling_price']) ? (float) $cost['selling_price'] : null;
            if ($canManageUnitCosts) {
                $product['unit_cost'] = isset($cost['unit_cost']) ? (float) $cost['unit_cost'] : null;
            }
        }
        unset($product);

        return response()->json([
            'products' => $products,
            'brands' => $this->registeredBrandNames(),
        ]);
    }

    /** Brand options + ingredient list for the create/edit form. */
    public function formData(Request $request)
    {
        return response()->json([
            'brands' => $this->registeredBrandNames(),
            'fundamentalIngredients' => self::FUNDAMENTAL_INGREDIENTS,
            'categories' => ['Oil Fragrance', 'Brand Perfume', 'Topwear', 'Accessories'],
            'sexCategories' => ['male', 'female', 'unisex', 'topwear', 'accessories'],
            // Unit cost is only shown to HQ Mikocheni / Super Admin; selling
            // price is editable by every product manager.
            'can_manage_unit_costs' => ProductCostService::canManageUnitCosts($this->user($request)),
        ]);
    }

    public function store(Request $request)
    {
        $this->assertWritable($request);

        $brands = $this->registeredBrandNames();

        $sexCategoryInput = $request->input('sex_category');
        if (is_string($sexCategoryInput)) {
            $sexCategoryInput = $sexCategoryInput !== '' ? array_map('trim', explode(',', $sexCategoryInput)) : [];
        }
        $sexCategoryInput = is_array($sexCategoryInput) ? array_values(array_filter($sexCategoryInput, fn ($v) => $v !== null && $v !== '')) : [];
        $request->merge(['sex_category' => $sexCategoryInput ?: null]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'brand' => ['nullable', Rule::in($brands)],
            'category' => 'required|in:Oil Fragrance,Brand Perfume,Topwear,Accessories',
            'sex_category' => 'nullable|array',
            'sex_category.*' => 'in:male,female,unisex,topwear,accessories',
            'fundamental_ingredient' => 'nullable|in:'.implode(',', self::FUNDAMENTAL_INGREDIENTS),
            'selling_price' => 'nullable|numeric|min:0',
            'unit_cost' => ProductCostService::canManageUnitCosts($this->user($request)) ? 'nullable|numeric|min:0' : 'prohibited',
            'images.*' => 'nullable|image|max:51200',
        ], [
            'brand.in' => 'The selected brand is not registered. Brands are added by the graphic designer.',
        ]);

        $category = $validated['category'];
        $sexCategory = !empty($validated['sex_category']) ? implode(',', $validated['sex_category']) : null;
        $fundamentalIngredient = in_array($category, ['Topwear', 'Accessories'], true)
            ? null
            : ($validated['fundamental_ingredient'] ?? null);
        $canManageUnitCosts = ProductCostService::canManageUnitCosts($this->user($request));

        $product = $this->supabase->insert('products', [
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'brand' => $validated['brand'] ?? null,
            'category' => $category,
            'sex_category' => $sexCategory,
            'fundamental_ingredient' => $fundamentalIngredient,
            'is_active' => true,
            'created_at' => now()->toIso8601String(),
            'updated_at' => now()->toIso8601String(),
        ]);

        // Eloquent mirror for SQLite compatibility, same as the website.
        // Skipped in local mode: the insert above already wrote that row to
        // the table Product reads, so mirroring it would store it twice.
        if ($product && $this->supabase->isRemote()) {
            \App\Models\Product::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'brand' => $validated['brand'] ?? null,
                'category' => $category,
                'sex_category' => $sexCategory,
                'fundamental_ingredient' => $fundamentalIngredient,
            ]);
        }

        if ($product) {
            $staff = $this->user($request);
            (new ProductCostService($this->supabase))->registerProduct(
                (int) $product['id'],
                isset($validated['selling_price']) ? (float) $validated['selling_price'] : null,
                $canManageUnitCosts && isset($validated['unit_cost']) ? (float) $validated['unit_cost'] : null,
                (int) ($staff['branch_id'] ?? 0),
                $staff['id'] ?? null,
                $canManageUnitCosts
            );
        }

        if ($request->hasFile('images')) {
            $cloudinary = new CloudinaryService;
            foreach ($request->file('images') as $index => $image) {
                $url = $cloudinary->upload($image, 'products');
                if ($url && $product) {
                    $this->supabase->insert('product_images', [
                        'product_id' => $product['id'],
                        'image_url' => $url,
                        'sort_order' => $index,
                        'created_at' => now()->toIso8601String(),
                        'updated_at' => now()->toIso8601String(),
                    ]);
                }
            }
        }

        return response()->json(['message' => 'Product created successfully.', 'product' => $product]);
    }

    /** Edit-form data: the product with its images plus valid brand options. */
    public function show(Request $request, int $productId)
    {
        $product = $this->supabase->find('products', $productId, '*, images:product_images(*)');
        if (! $product) {
            abort(404, 'Product not found.');
        }

        $brands = $this->registeredBrandNames();
        $currentBrand = trim((string) ($product['brand'] ?? ''));
        if ($currentBrand !== '' && ! in_array($currentBrand, $brands, true)) {
            $brands[] = $currentBrand;
        }

        $canManageUnitCosts = ProductCostService::canManageUnitCosts($this->user($request));
        unset($product['unit_cost'], $product['costing_volume']);
        $cost = (new ProductCostService($this->supabase))->forProduct($productId) ?? [];
        $product['selling_price'] = isset($cost['selling_price']) ? (float) $cost['selling_price'] : null;
        if ($canManageUnitCosts) {
            $product['unit_cost'] = isset($cost['unit_cost']) ? (float) $cost['unit_cost'] : null;
        }

        return response()->json([
            'product' => $product,
            'brands' => $brands,
            'fundamentalIngredients' => self::FUNDAMENTAL_INGREDIENTS,
        ]);
    }

    public function update(Request $request, int $productId)
    {
        $this->assertWritable($request);

        $currentProduct = $this->supabase->find('products', $productId);
        if (! $currentProduct) {
            abort(404, 'Product not found.');
        }

        $brands = $this->registeredBrandNames();
        $currentBrand = trim((string) ($currentProduct['brand'] ?? ''));
        if ($currentBrand !== '' && ! in_array($currentBrand, $brands, true)) {
            $brands[] = $currentBrand;
        }

        $sexCategoryInput = $request->input('sex_category');
        if (is_string($sexCategoryInput)) {
            $sexCategoryInput = $sexCategoryInput !== '' ? array_map('trim', explode(',', $sexCategoryInput)) : [];
        }
        $sexCategoryInput = is_array($sexCategoryInput) ? array_values(array_filter($sexCategoryInput, fn ($v) => $v !== null && $v !== '')) : [];
        $request->merge(['sex_category' => $sexCategoryInput ?: null]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'brand' => ['nullable', Rule::in($brands)],
            'category' => 'required|in:Oil Fragrance,Brand Perfume,Topwear,Accessories',
            'sex_category' => 'nullable|array',
            'sex_category.*' => 'in:male,female,unisex,topwear,accessories',
            'fundamental_ingredient' => 'nullable|in:'.implode(',', self::FUNDAMENTAL_INGREDIENTS),
            'is_active' => 'boolean',
            'selling_price' => 'nullable|numeric|min:0',
            'unit_cost' => ProductCostService::canManageUnitCosts($this->user($request)) ? 'nullable|numeric|min:0' : 'prohibited',
            'images.*' => 'nullable|image|max:51200',
        ], [
            'brand.in' => 'The selected brand is not registered. Brands are added by the graphic designer.',
        ]);

        $canManageUnitCosts = ProductCostService::canManageUnitCosts($this->user($request));
        $validated['is_active'] = $request->boolean('is_active');
        $validated['updated_at'] = now()->toIso8601String();
        $validated['sex_category'] = !empty($validated['sex_category']) ? implode(',', $validated['sex_category']) : null;
        if (in_array($validated['category'] ?? '', ['Topwear', 'Accessories'], true)) {
            $validated['fundamental_ingredient'] = null;
        }

        // Prices live on the product_costs row, not in the products table.
        $productData = collect($validated)->except(['images', 'updated_at', 'selling_price', 'unit_cost'])->all();

        $this->supabase->update('products', $productData, ['id' => $productId]);

        $costs = new ProductCostService($this->supabase);
        $staff = $this->user($request);
        if (array_key_exists('selling_price', $validated)) {
            $costs->updateSellingPrice(
                $productId,
                $validated['selling_price'] !== null ? (float) $validated['selling_price'] : null,
                (int) ($staff['branch_id'] ?? 0)
            );
        }
        if ($canManageUnitCosts && isset($validated['unit_cost'])) {
            $costs->assignUnitCost(
                $productId,
                (float) $validated['unit_cost'],
                $staff['id'] ?? null
            );
        }

        $product = $this->supabase->find('products', $productId);
        if ($product) {
            \App\Models\Product::where('name', $product['name'])->update($productData);
        }

        if ($request->hasFile('images')) {
            $cloudinary = new CloudinaryService;
            $existingImages = $this->supabase->query('product_images', [
                'product_id' => "eq.{$productId}",
            ]);
            $sortOffset = count($existingImages);

            foreach ($request->file('images') as $index => $image) {
                $url = $cloudinary->upload($image, 'products');
                if ($url) {
                    $this->supabase->insert('product_images', [
                        'product_id' => $productId,
                        'image_url' => $url,
                        'sort_order' => $sortOffset + $index,
                        'created_at' => now()->toIso8601String(),
                        'updated_at' => now()->toIso8601String(),
                    ]);
                }
            }
        }

        (new AuditService)->recordCriticalAction(
            'product_updated',
            'product_updated',
            'Product Updated',
            "Product ".($product['name'] ?? '')." was updated (id #{$productId}).",
            ['product_id' => $productId, 'product_name' => $product['name'] ?? null, 'validated' => array_keys($validated)],
            'products',
            (string) $productId
        );

        return response()->json(['message' => 'Product updated successfully.']);
    }

    /** Deactivate (never a hard delete), same as the website. */
    public function destroy(Request $request, int $productId)
    {
        $this->assertWritable($request);

        $this->supabase->update('products', [
            'is_active' => false,
            'updated_at' => now()->toIso8601String(),
        ], ['id' => $productId]);

        $product = $this->supabase->find('products', $productId);
        if ($product) {
            \App\Models\Product::where('name', $product['name'])->update(['is_active' => false]);

            (new AuditService)->recordCriticalAction(
                'product_deactivated',
                'product_deactivated',
                'Product Deactivated',
                "Product {$product['name']} was deactivated (id #{$productId}).",
                ['product_id' => $productId, 'product_name' => $product['name'] ?? null],
                'products',
                (string) $productId,
                ['is_active' => true],
                ['is_active' => false]
            );
        }

        return response()->json(['message' => 'Product deactivated.']);
    }

    public function removeImage(Request $request, int $imageId)
    {
        $this->assertWritable($request);

        $image = $this->supabase->find('product_images', $imageId);
        if (! $image) {
            abort(404, 'Image not found.');
        }

        $this->supabase->delete('product_images', ['id' => $imageId]);

        // The row is gone; the file behind it must not linger in Cloudinary.
        (new CloudinaryService)->deleteByUrl($image['image_url'] ?? null);

        return response()->json(['message' => 'Image removed.']);
    }
}
