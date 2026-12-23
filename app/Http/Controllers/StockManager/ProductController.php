<?php

namespace App\Http\Controllers\StockManager;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\AuditService;
use App\Services\CloudinaryService;
use App\Services\ProductCostService;
use App\Services\SupabaseService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends Controller
{
    public const FUNDAMENTAL_INGREDIENTS = [
        'Floral', 'Fresh/Citrus', 'Wood', 'Amber/Spicy', 'Fruity', 'Oud', 'Gourmand', 'Aromatic',
    ];

    private SupabaseService $supabase;

    public function __construct()
    {
        $this->supabase = new SupabaseService;
    }

    /**
     * All brand names registered in the brands table (managed by the graphic
     * designer). Product entry/edit is limited to these brands.
     */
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

        // Apply search filter in PHP
        if ($request->search) {
            $search = strtolower($request->search);
            $products = array_filter($products, function ($p) use ($search) {
                return str_contains(strtolower($p['name'] ?? ''), $search)
                    || str_contains(strtolower($p['brand'] ?? ''), $search)
                    || str_contains(strtolower($p['category'] ?? ''), $search)
                    || str_contains(strtolower($p['fundamental_ingredient'] ?? ''), $search);
            });
        }

        $products = collect(array_values($products))->map(function ($p) {
            if (isset($p['images'])) {
                // Supabase embeds return arrays of arrays — cast each image to
                // an object so views can use ->image_url safely.
                $p['images'] = collect($p['images'])->map(fn ($img) => (object) $img);
            }

            return (object) $p;
        });

        // Prices live on the product's central cost row. The unit cost is
        // attached only for HQ/Super Admin, so it never reaches another
        // branch's page or its HTML.
        $canManageUnitCosts = ProductCostService::canManageUnitCosts();
        $costs = (new ProductCostService($this->supabase))->forProducts($products->pluck('id')->all());
        $products = $products->map(function ($product) use ($costs, $canManageUnitCosts) {
            $cost = $costs[(int) $product->id] ?? [];
            $product->selling_price = isset($cost['selling_price']) ? (float) $cost['selling_price'] : null;
            if ($canManageUnitCosts) {
                $product->unit_cost = isset($cost['unit_cost']) ? (float) $cost['unit_cost'] : null;
            }

            return $product;
        });

        return view('stock-manager.products.index', compact('products', 'canManageUnitCosts'));
    }

    public function create()
    {
        return view('stock-manager.products.create', [
            'brands' => $this->registeredBrandNames(),
            'canManageUnitCosts' => ProductCostService::canManageUnitCosts(),
        ]);
    }

    public function store(Request $request)
    {
        $brands = $this->registeredBrandNames();

        $canManageUnitCosts = ProductCostService::canManageUnitCosts();

        // Normalize sex_category to support multiple selections.
        $sexCategoryInput = $request->input('sex_category');
        if (is_string($sexCategoryInput)) {
            $sexCategoryInput = $sexCategoryInput !== '' ? array_map('trim', explode(',', $sexCategoryInput)) : [];
        }
        $sexCategoryInput = is_array($sexCategoryInput) ? array_values(array_filter($sexCategoryInput, fn ($v) => $v !== null && $v !== '')) : [];
        $request->merge(['sex_category' => $sexCategoryInput ?: null]);

        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'brand' => ['nullable', Rule::in($brands)],
            'category' => 'required|in:Oil Fragrance,Brand Perfume,Topwear,Accessories',
            'sex_category' => 'nullable|array',
            'sex_category.*' => 'in:male,female,unisex,topwear,accessories',
            'fundamental_ingredient' => 'nullable|in:'.implode(',', self::FUNDAMENTAL_INGREDIENTS),
            'selling_price' => 'nullable|numeric|min:0',
            'images.*' => 'nullable|image|max:51200',
        ];

        // Only an authorized user may even submit a cost; the value is ignored
        // for everyone else below regardless of what the request carries.
        if ($canManageUnitCosts) {
            $rules['unit_cost'] = 'nullable|numeric|min:0';
        }

        $validated = $request->validate($rules, [
            'brand.in' => 'The selected brand is not registered. Brands are added by the graphic designer.',
        ]);

        $category = $validated['category'];
        $sexCategory = !empty($validated['sex_category']) ? implode(',', $validated['sex_category']) : null;
        $fundamentalIngredient = in_array($category, ['Topwear', 'Accessories'], true)
            ? null
            : ($validated['fundamental_ingredient'] ?? null);

        // SupabaseService writes to the same products table in both modes.
        // There is no second Eloquent copy to keep in sync: the old mirror here
        // created a second, visible product row on the live site.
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

        // Product-level pricing: the product, not each branch_stock row, now
        // owns its selling price and unit cost. A branch manager's product has
        // no cost yet, so it lands in the HQ Unit Costs pending queue.
        if ($product) {
            (new ProductCostService($this->supabase))->registerProduct(
                (int) $product['id'],
                isset($validated['selling_price']) ? (float) $validated['selling_price'] : null,
                $canManageUnitCosts && isset($validated['unit_cost']) ? (float) $validated['unit_cost'] : null,
                (int) (auth()->user()->branch_id ?? 0),
                auth()->user()->supabase_id ?? auth()->id(),
                $canManageUnitCosts
            );
        }

        // Upload images to Cloudinary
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

        return redirect()->route('stock-manager.products.index')->with('success', 'Product created successfully.');
    }

    public function edit($productId)
    {
        $product = $this->supabase->find('products', $productId, '*, images:product_images(*)');
        if (! $product) {
            abort(404);
        }

        if (isset($product['images'])) {
            $product['images'] = collect($product['images'])->map(fn ($img) => (object) $img);
        }

        // Always include the product's current brand even if it isn't in the
        // registered list (e.g. a brand removed by the graphic designer), so
        // the dropdown never loses the existing value.
        $brands = $this->registeredBrandNames();
        $currentBrand = trim((string) ($product['brand'] ?? ''));
        if ($currentBrand !== '' && ! in_array($currentBrand, $brands, true)) {
            $brands[] = $currentBrand;
        }

        $canManageUnitCosts = ProductCostService::canManageUnitCosts();

        return view('stock-manager.products.edit', [
            'product' => (object) $product,
            'brands' => $brands,
            'canManageUnitCosts' => $canManageUnitCosts,
            'productCost' => (new ProductCostService($this->supabase))->forProduct((int) $productId) ?? [],
        ]);
    }

    public function update(Request $request, $productId)
    {
        $currentProduct = $this->supabase->find('products', $productId);
        if (! $currentProduct) {
            abort(404);
        }

        $brands = $this->registeredBrandNames();
        $currentBrand = trim((string) ($currentProduct['brand'] ?? ''));
        if ($currentBrand !== '' && ! in_array($currentBrand, $brands, true)) {
            $brands[] = $currentBrand;
        }

        $canManageUnitCosts = ProductCostService::canManageUnitCosts();

        // Normalize sex_category to support multiple selections.
        $sexCategoryInput = $request->input('sex_category');
        if (is_string($sexCategoryInput)) {
            $sexCategoryInput = $sexCategoryInput !== '' ? array_map('trim', explode(',', $sexCategoryInput)) : [];
        }
        $sexCategoryInput = is_array($sexCategoryInput) ? array_values(array_filter($sexCategoryInput, fn ($v) => $v !== null && $v !== '')) : [];
        $request->merge(['sex_category' => $sexCategoryInput ?: null]);

        $rules = [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'brand' => ['nullable', Rule::in($brands)],
            'category' => 'required|in:Oil Fragrance,Brand Perfume,Topwear,Accessories',
            'sex_category' => 'nullable|array',
            'sex_category.*' => 'in:male,female,unisex,topwear,accessories',
            'fundamental_ingredient' => 'nullable|in:'.implode(',', self::FUNDAMENTAL_INGREDIENTS),
            'selling_price' => 'nullable|numeric|min:0',
            'is_active' => 'boolean',
            'images.*' => 'nullable|image|max:51200',
        ];

        if ($canManageUnitCosts) {
            $rules['unit_cost'] = 'nullable|numeric|min:0';
        }

        $validated = $request->validate($rules, [
            'brand.in' => 'The selected brand is not registered. Brands are added by the graphic designer.',
        ]);

        $validated['is_active'] = $request->boolean('is_active');
        $validated['updated_at'] = now()->toIso8601String();
        $validated['sex_category'] = !empty($validated['sex_category']) ? implode(',', $validated['sex_category']) : null;
        if (in_array($validated['category'] ?? '', ['Topwear', 'Accessories'], true)) {
            $validated['fundamental_ingredient'] = null;
        }

        // Only persist the product's own data columns — prices live on the
        // product_costs row, and file uploads/timestamps are not columns.
        $productData = collect($validated)->except(['images', 'updated_at', 'selling_price', 'unit_cost'])->all();

        $this->supabase->update('products', $productData, ['id' => $productId]);

        // Pricing follows the product, not the stock rows.
        $costs = new ProductCostService($this->supabase);
        if (array_key_exists('selling_price', $validated)) {
            $costs->updateSellingPrice(
                (int) $productId,
                $validated['selling_price'] !== null ? (float) $validated['selling_price'] : null,
                (int) (auth()->user()->branch_id ?? 0)
            );
        }
        if ($canManageUnitCosts && isset($validated['unit_cost'])) {
            $costs->assignUnitCost(
                (int) $productId,
                (float) $validated['unit_cost'],
                auth()->user()->supabase_id ?? auth()->id()
            );
        }

        // Also update in SQLite by matching name
        $product = $this->supabase->find('products', $productId);
        if ($product) {
            Product::where('name', $product['name'])->update($productData);
        }

        if ($request->hasFile('images')) {
            $cloudinary = new CloudinaryService;
            // Get current image count for sort_order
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
            "Product {$product['name']} was updated (id #{$productId}).",
            ['product_id' => $productId, 'product_name' => $product['name'] ?? null, 'validated' => array_keys($validated)],
            'products',
            (string) $productId
        );

        return redirect()->route('stock-manager.products.index')->with('success', 'Product updated successfully.');
    }

    public function destroy($productId)
    {
        $this->supabase->update('products', [
            'is_active' => false,
            'updated_at' => now()->toIso8601String(),
        ], ['id' => $productId]);

        // Also update SQLite
        $product = $this->supabase->find('products', $productId);
        if ($product) {
            Product::where('name', $product['name'])->update(['is_active' => false]);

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

        return redirect()->route('stock-manager.products.index')->with('success', 'Product deactivated.');
    }

    public function removeImage($imageId)
    {
        $image = $this->supabase->find('product_images', $imageId);
        if (! $image) {
            abort(404);
        }

        $productId = $image['product_id'];
        $this->supabase->delete('product_images', ['id' => $imageId]);

        // The row is gone; the file behind it must not linger in Cloudinary.
        (new CloudinaryService)->deleteByUrl($image['image_url'] ?? null);

        return redirect()->route('stock-manager.products.edit', $productId)->with('success', 'Image removed.');
    }
}
