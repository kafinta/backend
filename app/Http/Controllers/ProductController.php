<?php

namespace App\Http\Controllers;

use App\Events\ProductCreated;
use App\Events\ProductStatusChanged;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\ImprovedController;
use App\Models\Product;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\Location;
use App\Models\Subcategory;
use App\Models\Image;
use App\Services\ProductService;
use App\Services\FileService;
use App\Services\ProductAttributeService;
use App\Services\ProductImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\ProductListResource;
use App\Http\Resources\ProductResource;

class ProductController extends ImprovedController
{
    protected $productService;
    protected $fileService;
    protected $imageController;
    protected $attributeService;
    protected $imageService;

    public function __construct(
        ProductService $productService,
        FileService $fileService,
        ImageController $imageController,
        ProductAttributeService $attributeService,
        ProductImageService $imageService
    ) {
        $this->middleware(['auth:sanctum'])->except([
            'index',
            'show',
            'showBySlug',
            'getAttributes',
            'topProducts',
            'trendingProducts',
            'featuredProducts',
            'byCategory',
            'search',
        ]);
        $this->productService   = $productService;
        $this->fileService      = $fileService;
        $this->imageController  = $imageController;
        $this->attributeService = $attributeService;
        $this->imageService     = $imageService;
    }

    // ===== PUBLIC PRODUCT LISTING =====

    /**
     * Unified product listing.
     * All filters are independent and optional — no forced sequence.
     * Supports: category_id, location_id (single or array), subcategory_id (single or array),
     *           search, min_price, max_price, is_featured, seller_id, attributes, sort_*, stock_status.
     */
    public function index(Request $request)
    {
        try {
            $rules = [
                'per_page'       => 'sometimes|integer|min:1|max:100',
                'search'         => 'sometimes|string|max:255',
                'keyword'        => 'sometimes|string|max:255',
                'category_id'    => 'sometimes|integer|exists:categories,id',
                'min_price'      => 'sometimes|numeric|min:0',
                'max_price'      => 'sometimes|numeric|min:0',
                'is_featured'    => 'sometimes|boolean',
                'seller_id'      => 'sometimes|integer|exists:users,id',
                'sort_by'        => 'sometimes|in:name,price,created_at,updated_at,relevance,top,trending',
                'sort_direction' => 'sometimes|in:asc,desc',
                'stock_status'   => 'sometimes|in:in_stock,out_of_stock',
                'attributes'     => 'sometimes|array',
            ];

            // subcategory_id — single or array
            if ($request->has('subcategory_id')) {
                if (is_array($request->input('subcategory_id'))) {
                    $rules['subcategory_id']   = 'array';
                    $rules['subcategory_id.*'] = 'integer|exists:subcategories,id';
                } else {
                    $rules['subcategory_id'] = 'integer|exists:subcategories,id';
                }
            }

            // location_id — single or array
            if ($request->has('location_id')) {
                if (is_array($request->input('location_id'))) {
                    $rules['location_id']   = 'array';
                    $rules['location_id.*'] = 'integer|exists:locations,id';
                } else {
                    $rules['location_id'] = 'integer|exists:locations,id';
                }
            }

            $validator = Validator::make($request->all(), $rules);
            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $searchTerm = $request->filled('search') ? $request->input('search') : $request->input('keyword');
            $hasSearch  = $searchTerm && !empty(trim($searchTerm));

            $perPage = $request->input('per_page', 15);
            $filters = $request->only([
                'subcategory_id', 'category_id', 'location_id',
                'min_price', 'max_price',
                'is_featured', 'seller_id',
                'sort_by', 'sort_direction', 'stock_status', 'attributes',
            ]);

            if ($hasSearch) {
                $filters['search']  = $searchTerm;
                $filters['keyword'] = $searchTerm;
            }

            $filters['status'] = 'active';

            $result      = $this->productService->getTargetedProductListing($filters, $perPage);
            $products    = $result['products'];
            $filtersMeta = $result['filters'];

            return $this->respondWithSuccess('Products retrieved successfully', 200, [
                'products'   => ProductListResource::collection($products->items()),
                'pagination' => [
                    'current_page'  => $products->currentPage(),
                    'last_page'     => $products->lastPage(),
                    'per_page'      => $products->perPage(),
                    'total'         => $products->total(),
                    'has_more_pages'=> $products->hasMorePages(),
                ],
                'filters' => $filtersMeta,
            ]);
        } catch (\Exception $e) {
            Log::error('Error retrieving products', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error retrieving products: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Display the specified product.
     */
    public function show(Product $product)
    {
        try {
            $user = auth('sanctum')->user() ?? auth()->user();
            if ($product->status !== 'active' && (!$user || (!$user->hasRole('admin') && $user->id !== $product->user_id))) {
                return $this->respondWithError('Product not found', 404);
            }

            $product->load([
                'category',
                'subcategory',
                'images',
                'locations',
                'attributeValues.attribute',
                'variants' => fn($q) => $q->with(['images', 'attributeValues.attribute']),
                'reviews' => fn($q) => $q->where('status', 'active')
                    ->whereNull('parent_review_id')
                    ->with(['user', 'replies.user'])
                    ->latest()
                    ->limit(3),
                'user' => function ($query) {
                    $query->select('id');
                    $query->with(['seller' => fn($q) => $q->select('id', 'user_id', 'business_name')]);
                },
            ])->loadCount([
                'reviews as active_reviews_count' => fn($q) => $q->where('status', 'active')->whereNull('parent_review_id'),
            ]);
            $this->attachVerifiedPurchaseFlags($product);

            return $this->respondWithSuccess('Product retrieved successfully', 200, new ProductResource($product));
        } catch (\Exception $e) {
            Log::error('Error retrieving product', [
                'error'      => $e->getMessage(),
                'product_id' => $product->id,
                'trace'      => $e->getTraceAsString(),
            ]);
            return $this->respondWithError('Error retrieving product', 500);
        }
    }

    /**
     * Display the specified product by slug.
     */
    public function showBySlug($slug)
    {
        try {
            $product = Product::where('slug', $slug)
                ->with([
                    'category',
                    'subcategory',
                    'images',
                    'locations',
                    'attributeValues.attribute',
                    'variants' => fn($q) => $q->with(['images', 'attributeValues.attribute']),
                    'reviews' => fn($q) => $q->where('status', 'active')
                        ->whereNull('parent_review_id')
                        ->with(['user', 'replies.user'])
                        ->latest()
                        ->limit(3),
                    'user' => function ($query) {
                        $query->select('id');
                        $query->with(['seller' => fn($q) => $q->select('id', 'user_id', 'business_name')]);
                    },
                ])
                ->withCount([
                    'reviews as active_reviews_count' => fn($q) => $q->where('status', 'active')->whereNull('parent_review_id'),
                ])
                ->first();

            if (!$product) {
                return $this->respondWithError('Product not found', 404);
            }

            $user = auth('sanctum')->user() ?? auth()->user();
            if ($product->status !== 'active' && (!$user || (!$user->hasRole('admin') && $user->id !== $product->user_id))) {
                return $this->respondWithError('Product not found', 404);
            }

            $this->attachVerifiedPurchaseFlags($product);

            return $this->respondWithSuccess('Product retrieved successfully', 200, new ProductResource($product));
        } catch (\Exception $e) {
            Log::error('Error retrieving product by slug', [
                'error' => $e->getMessage(),
                'slug'  => $slug,
                'trace' => $e->getTraceAsString(),
            ]);
            return $this->respondWithError('Error retrieving product', 500);
        }
    }

    /**
     * Remove the specified product.
     */
    public function destroy(Product $product)
    {
        try {
            if (!Auth::user()->hasRole('admin') && Auth::id() !== $product->user_id) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $result = $this->productService->deleteProduct($product);
            if ($result) {
                return $this->respondWithSuccess('Product deleted successfully', 200);
            }
            return $this->respondWithError('Failed to delete product', 500);
        } catch (\Exception $e) {
            Log::error('Error deleting product', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error deleting product: ' . $e->getMessage(), 500);
        }
    }

    private function attachVerifiedPurchaseFlags(Product $product): void
    {
        if (!$product->relationLoaded('reviews') || $product->reviews->isEmpty()) {
            return;
        }

        $verifiedUserIds = \App\Models\Order::where('status', 'delivered')
            ->whereHas('orderItems', fn($q) => $q->where('product_id', $product->id))
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->all();

        $product->reviews->each(function ($review) use ($verifiedUserIds) {
            $review->verified_purchase = in_array($review->user_id, $verifiedUserIds, true);
        });
    }

    // ===== STEP-BY-STEP PRODUCT CREATION =====

    private function generateUniqueSlug(string $name, ?int $ignoreProductId = null): string
    {
        $baseSlug = \Illuminate\Support\Str::slug($name);
        $slug     = $baseSlug;
        $i        = 2;
        while (Product::where('slug', $slug)
            ->when($ignoreProductId, fn($q) => $q->where('id', '!=', $ignoreProductId))
            ->exists()) {
            $slug = $baseSlug . '-' . $i++;
        }
        return $slug;
    }

    /**
     * Step 1: Create basic product information.
     * Accepts location_ids[] (optional, array of room IDs) instead of location_id.
     */
    public function createBasicInfo(Request $request)
    {
        DB::beginTransaction();
        try {
            $validator = Validator::make($request->all(), [
                'name'            => 'required|string|max:255',
                'description'     => 'required|string',
                'price'           => 'required|numeric|gt:0',
                'subcategory_id'  => 'required|exists:subcategories,id',
                'location_ids'    => 'nullable|array',
                'location_ids.*'  => 'integer|exists:locations,id',
                'status'          => 'sometimes|in:draft,active',
                'manage_stock'    => 'required|boolean',
                'stock_quantity'  => 'required_if:manage_stock,true|integer|min:0',
                'images'          => 'sometimes|array|max:' . ProductImageService::MAX_IMAGES_PER_PRODUCT,
                'images.*'        => 'image|mimes:jpeg,png,jpg,gif|max:2048',
                'discount_type'   => 'nullable|in:percent,fixed',
                'discount_value'  => 'nullable|numeric|min:0',
                'discount_start'  => 'nullable|date',
                'discount_end'    => 'nullable|date|after_or_equal:discount_start',
            ]);

            if ($validator->fails()) {
                DB::rollBack();
                return $this->respondWithError($validator->errors(), 422);
            }

            $data            = $validator->validated();
            $locationIds     = $data['location_ids'] ?? [];
            unset($data['location_ids']); // not a products column

            $data['user_id'] = auth()->id();
            $data['status']  = $data['status'] ?? 'draft';
            $data['slug']    = $this->generateUniqueSlug($data['name']);

            if (!$data['manage_stock']) {
                $data['stock_quantity'] = 0;
            }

            if (isset($data['discount_type'])) {
                if (!isset($data['discount_value'])) {
                    DB::rollBack();
                    return $this->respondWithError('Discount value is required when discount type is set.', 422);
                }
                if ($data['discount_type'] === 'percent' && ($data['discount_value'] < 0 || $data['discount_value'] > 100)) {
                    DB::rollBack();
                    return $this->respondWithError('Percent discount must be between 0 and 100.', 422);
                }
                if ($data['discount_type'] === 'fixed' && isset($data['price']) && $data['discount_value'] > $data['price']) {
                    DB::rollBack();
                    return $this->respondWithError('Fixed discount cannot exceed the product price.', 422);
                }
            }

            $product = Product::create($data);
            $product->syncAttributesFromSubcategory();

            // Sync room tags
            if (!empty($locationIds)) {
                $product->locations()->sync($locationIds);
            }

            $isFirstProduct = Product::where('user_id', auth()->id())->count() === 1;
            event(new ProductCreated($product, $isFirstProduct));

            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $imageFile) {
                    $path = $this->fileService->uploadFile($imageFile, 'products/' . $product->id);
                    if ($path) {
                        $product->images()->create(['path' => $path]);
                    }
                }
            }

            DB::commit();

            return $this->respondWithSuccess(
                'Basic product information and inventory saved successfully',
                201,
                new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues']))
            );
        } catch (\Illuminate\Database\QueryException $e) {
            DB::rollBack();
            if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'products_slug_unique')) {
                return $this->respondWithError('You already have a product with a similar name. Please choose a different name.', 422);
            }
            return $this->respondWithError('Failed to create basic product info: ' . $e->getMessage(), 500);
        } catch (\Exception $e) {
            DB::rollBack();
            return $this->respondWithError('Failed to create basic product info: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update basic product information.
     * Accepts location_ids[] (optional); passing an empty array clears all room tags.
     */
    public function updateBasicInfo(Request $request, Product $product)
    {
        try {
            if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $validator = Validator::make($request->all(), [
                'name'              => 'sometimes|string|max:255',
                'description'       => 'sometimes|string',
                'price'             => 'sometimes|numeric|gt:0',
                'subcategory_id'    => 'sometimes|exists:subcategories,id',
                'location_ids'      => 'sometimes|nullable|array',
                'location_ids.*'    => 'integer|exists:locations,id',
                'manage_stock'      => 'sometimes|boolean',
                'stock_quantity'    => 'sometimes|integer|min:0',
                'images'            => 'sometimes|array|max:' . ProductImageService::MAX_IMAGES_PER_PRODUCT,
                'images.*'          => 'image|mimes:jpeg,png,jpg,gif|max:2048',
                'delete_image_ids'  => 'sometimes|array',
                'delete_image_ids.*'=> 'integer|exists:images,id',
                'discount_type'     => 'nullable|in:percent,fixed',
                'discount_value'    => 'nullable|numeric|min:0',
                'discount_start'    => 'nullable|date',
                'discount_end'      => 'nullable|date|after_or_equal:discount_start',
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $data        = $validator->validated();
            $locationIds = array_key_exists('location_ids', $data) ? ($data['location_ids'] ?? []) : null;
            unset($data['location_ids']);

            $newImageCount = count($data['images'] ?? []);
            if ($newImageCount > 0 && !$this->imageService->canAddImages(
                $product,
                $newImageCount,
                $data['delete_image_ids'] ?? []
            )) {
                return $this->respondWithError(
                    'Cannot add images. Maximum limit of ' . ProductImageService::MAX_IMAGES_PER_PRODUCT . ' would be exceeded.',
                    422
                );
            }

            if (isset($data['discount_type'])) {
                if (!isset($data['discount_value'])) {
                    return $this->respondWithError('Discount value is required when discount type is set.', 422);
                }
                if ($data['discount_type'] === 'percent' && ($data['discount_value'] < 0 || $data['discount_value'] > 100)) {
                    return $this->respondWithError('Percent discount must be between 0 and 100.', 422);
                }
                $price = $data['price'] ?? $product->price;
                if ($data['discount_type'] === 'fixed' && $data['discount_value'] > $price) {
                    return $this->respondWithError('Fixed discount cannot exceed the product price.', 422);
                }
            }

            if (isset($data['name']) && $data['name'] !== $product->name) {
                $data['slug'] = $this->generateUniqueSlug($data['name'], $product->id);
            }

            if (isset($data['manage_stock']) && !$data['manage_stock']) {
                $data['stock_quantity'] = 0;
            }

            $subcategoryChanged = isset($data['subcategory_id']) && $data['subcategory_id'] != $product->subcategory_id;
            $product->update($data);

            if ($subcategoryChanged) {
                $product->syncAttributesFromSubcategory();
            }

            // Sync room tags only if the key was present in the request
            if ($locationIds !== null) {
                $product->locations()->sync($locationIds);
            }

            if ($request->hasFile('images')) {
                foreach ($request->file('images') as $imageFile) {
                    $path = $this->fileService->uploadFile($imageFile, 'products/' . $product->id);
                    if ($path) {
                        $product->images()->create(['path' => $path]);
                    }
                }
            }

            if (!empty($data['delete_image_ids'])) {
                foreach ($data['delete_image_ids'] as $imageId) {
                    $image = $product->images()->find($imageId);
                    if ($image) {
                        $this->fileService->deleteFile($image->path);
                        $image->delete();
                    }
                }
            }

            return $this->respondWithSuccess(
                'Basic product information updated successfully',
                200,
                new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues']))
            );
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to update basic product info: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Step 2: Add / replace product attributes.
     *
     * For 'options' type attributes supply value_id.
     * For 'number' or 'text' type attributes supply custom_value instead.
     *
     * Request body:
     *   attributes: [
     *     { attribute_id: 1, value_id: 5 },              // options
     *     { attribute_id: 2, custom_value: "220" },       // number/text
     *   ]
     */
    public function addAttributes(Request $request, Product $product)
    {
        try {
            if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $validator = Validator::make($request->all(), [
                'attributes'              => 'required|array',
                'attributes.*.attribute_id' => 'required|integer|exists:attributes,id',
                // value_id or custom_value must be present (validated per-attribute below)
                'attributes.*.value_id'   => 'sometimes|nullable|integer|exists:attribute_values,id',
                'attributes.*.custom_value' => 'sometimes|nullable|string|max:500',
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $attributePairs = $request->input('attributes');

            // Per-attribute validation: check type and ensure the right field is provided
            foreach ($attributePairs as $index => $pair) {
                $attributeId = $pair['attribute_id'];
                $attribute   = Attribute::find($attributeId);

                if (!$attribute) {
                    return $this->respondWithError("Attribute ID {$attributeId} not found.", 422);
                }

                // Must belong to this product's subcategory
                $belongsToSubcategory = $product->subcategory->attributes()
                    ->where('attributes.id', $attributeId)
                    ->exists();

                if (!$belongsToSubcategory) {
                    return $this->respondWithError(
                        "Attribute '{$attribute->name}' does not belong to subcategory '{$product->subcategory->name}'.",
                        422
                    );
                }

                if ($attribute->acceptsCustomValue()) {
                    // number/text — custom_value required
                    if (empty($pair['custom_value'])) {
                        return $this->respondWithError(
                            "Attribute '{$attribute->name}' (type: {$attribute->value_type}) requires a custom_value.",
                            422
                        );
                    }
                    if ($attribute->value_type === 'number' && !is_numeric($pair['custom_value'])) {
                        return $this->respondWithError(
                            "Attribute '{$attribute->name}' requires a numeric custom_value.",
                            422
                        );
                    }
                } else {
                    // options — value_id required and must belong to this attribute
                    if (empty($pair['value_id'])) {
                        return $this->respondWithError(
                            "Attribute '{$attribute->name}' requires a value_id.",
                            422
                        );
                    }
                    $valueExists = \App\Models\AttributeValue::where('id', $pair['value_id'])
                        ->where('attribute_id', $attributeId)
                        ->exists();
                    if (!$valueExists) {
                        return $this->respondWithError(
                            "Value ID {$pair['value_id']} does not belong to attribute '{$attribute->name}'.",
                            422
                        );
                    }
                }
            }

            // Hand off to the service (replace = true: full replacement of attribute set)
            $this->attributeService->handleAttributeUpdate($product, ['replace' => $attributePairs]);

            return $this->respondWithSuccess(
                'Product attributes updated successfully',
                200,
                new ProductResource($product->load(['category', 'subcategory', 'locations', 'attributeValues.attribute', 'images']))
            );
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to update attributes: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Step 3: Upload images.
     */
    public function uploadImages(Request $request, Product $product)
    {
        try {
            if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $validator = Validator::make($request->all(), [
                'images'   => 'required|array|max:' . ProductImageService::MAX_IMAGES_PER_PRODUCT,
                'images.*' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            if (!$this->imageService->canAddImages($product, count($request->file('images', [])))) {
                return $this->respondWithError(
                    'Cannot add images. Maximum limit of ' . ProductImageService::MAX_IMAGES_PER_PRODUCT . ' would be exceeded.',
                    422
                );
            }

            foreach ($request->file('images') as $imageFile) {
                $path = $this->fileService->uploadFile($imageFile, 'products/' . $product->id);
                if ($path) {
                    $product->images()->create(['path' => $path]);
                }
            }

            return $this->respondWithSuccess(
                'Images uploaded successfully',
                200,
                new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues.attribute']))
            );
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to upload images: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Step 4: Review and publish.
     */
    public function reviewAndPublish(Request $request, Product $product)
    {
        try {
            if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            if (!$product->name || !$product->description || !$product->price || !$product->subcategory_id) {
                return $this->respondWithError('Product cannot be published: Missing required information.', 422);
            }

            if ($product->subcategory && $product->subcategory->attributes()->exists() && !$product->attributeValues()->exists()) {
                return $this->respondWithError('Product cannot be published: No attributes set.', 422);
            }

            // Enforce is_required attributes from the subcategory schema
            $requiredAttributes = $product->subcategory->attributes()
                ->wherePivot('is_required', true)
                ->get();

            if ($requiredAttributes->isNotEmpty()) {
                $setAttributeIds = \Illuminate\Support\Facades\DB::table('product_attribute_values')
                    ->where('product_id', $product->id)
                    ->pluck('attribute_id')
                    ->toArray();

                $missing = $requiredAttributes->filter(
                    fn($attr) => !in_array($attr->id, $setAttributeIds)
                );

                if ($missing->isNotEmpty()) {
                    return $this->respondWithError(
                        'Product cannot be published: Missing required attributes: ' .
                        $missing->pluck('name')->implode(', '),
                        422
                    );
                }
            }

            if (!$product->images()->exists()) {
                return $this->respondWithError('Product cannot be published: No images uploaded.', 422);
            }

            $product->update(['status' => 'active']);

            return $this->respondWithSuccess(
                'Product published successfully',
                200,
                new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues.attribute']))
            );
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to publish product: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Update product status.
     */
    public function updateStatus(Request $request, Product $product)
    {
        try {
            $user = auth()->user();

            if (!$user->hasRole('admin') && $product->user_id !== $user->id) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $allowedStatuses = $user->hasRole('admin')
                ? ['active', 'paused', 'denied', 'out_of_stock']
                : ['active', 'paused'];

            $validator = Validator::make($request->all(), [
                'status' => 'required|in:' . implode(',', $allowedStatuses),
                'reason' => 'required_if:status,denied|string|max:500',
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $newStatus = $request->input('status');
            $oldStatus = $product->status;

            if (!$user->hasRole('admin')) {
                if ($product->status === 'draft') {
                    return $this->respondWithError('Cannot change status of draft products. Use publish endpoint instead.', 422);
                }
                if ($product->status === 'denied') {
                    return $this->respondWithError('Cannot change status of denied products. Contact admin for review.', 422);
                }
            }

            $updateData   = ['status' => $newStatus];
            $denialReason = '';

            if ($newStatus === 'denied' && $request->has('reason')) {
                $denialReason             = $request->input('reason');
                $updateData['denial_reason'] = $denialReason;
            }

            $product->update($updateData);

            if ($oldStatus !== $newStatus) {
                event(new ProductStatusChanged($product, $oldStatus, $newStatus, $denialReason));
            }

            $message = match ($newStatus) {
                'active'      => 'Product activated successfully',
                'paused'      => 'Product paused successfully',
                'denied'      => 'Product denied successfully',
                'out_of_stock'=> 'Product marked as out of stock',
                default       => 'Product status updated successfully',
            };

            return $this->respondWithSuccess(
                $message,
                200,
                new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues.attribute']))
            );
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to update product status: ' . $e->getMessage(), 500);
        }
    }

    // ===== DISCOUNT MANAGEMENT =====

    public function updateDiscount(Request $request, Product $product)
    {
        if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
            return $this->respondWithError('Unauthorized', 403);
        }

        $validator = Validator::make($request->all(), [
            'discount_type'  => 'required|in:percent,fixed',
            'discount_value' => 'required|numeric|min:0',
            'discount_start' => 'nullable|date',
            'discount_end'   => 'nullable|date|after_or_equal:discount_start',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $data = $validator->validated();

        if ($data['discount_type'] === 'percent' && $data['discount_value'] > 100) {
            return $this->respondWithError('Percent discount must be between 0 and 100.', 422);
        }
        if ($data['discount_type'] === 'fixed' && $data['discount_value'] > $product->price) {
            return $this->respondWithError('Fixed discount cannot exceed the product price.', 422);
        }

        $product->update([
            'discount_type'  => $data['discount_type'],
            'discount_value' => $data['discount_value'],
            'discount_start' => $data['discount_start'] ?? null,
            'discount_end'   => $data['discount_end'] ?? null,
        ]);

        return $this->respondWithSuccess(
            'Product discount updated successfully',
            200,
            new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues.attribute']))
        );
    }

    public function removeDiscount(Request $request, Product $product)
    {
        if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
            return $this->respondWithError('Unauthorized', 403);
        }

        $product->update([
            'discount_type'  => null,
            'discount_value' => null,
            'discount_start' => null,
            'discount_end'   => null,
        ]);

        return $this->respondWithSuccess(
            'Product discount removed successfully',
            200,
            new ProductResource($product->load(['category', 'subcategory', 'locations', 'images', 'attributeValues.attribute']))
        );
    }

    // ===== SELLER PRODUCT MANAGEMENT =====

    /**
     * Get products for the authenticated seller.
     * category_id and location_id are now independent optional filters.
     */
    public function myProducts(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'status'         => 'sometimes|in:draft,active,paused,denied,out_of_stock',
                'sort_by'        => 'sometimes|in:name,price,created_at,updated_at,stock_quantity',
                'sort_direction' => 'sometimes|in:asc,desc',
                'stock_status'   => 'sometimes|in:in_stock,out_of_stock,low_stock',
                'keyword'        => 'sometimes|string|max:255',
                'category_id'    => 'sometimes|integer|exists:categories,id',
                'subcategory_id' => 'sometimes|integer|exists:subcategories,id',
                'location_id'    => 'sometimes|integer|exists:locations,id',
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $filters = $request->only([
                'status', 'sort_by', 'sort_direction', 'stock_status',
                'keyword', 'category_id', 'subcategory_id', 'location_id',
            ]);
            $filters['seller_id'] = auth()->id();

            $products = $this->productService->searchProducts($filters, 10, false);

            return $this->respondWithSuccess('Your products retrieved successfully', 200, [
                'products'   => ProductResource::collection($products->items()),
                'pagination' => [
                    'current_page'  => $products->currentPage(),
                    'last_page'     => $products->lastPage(),
                    'per_page'      => $products->perPage(),
                    'total'         => $products->total(),
                    'has_more_pages'=> $products->hasMorePages(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error retrieving seller products', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error retrieving your products: ' . $e->getMessage(), 500);
        }
    }

    public function myProductStats()
    {
        try {
            $stats = $this->productService->getSellerProductStats(auth()->id());
            return $this->respondWithSuccess('Product statistics retrieved successfully', 200, $stats);
        } catch (\Exception $e) {
            Log::error('Error retrieving seller product stats', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error retrieving product statistics: ' . $e->getMessage(), 500);
        }
    }

    public function bulkUpdateStatus(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'product_ids'   => 'required|array|min:1',
                'product_ids.*' => 'integer|exists:products,id',
                'status'        => 'required|in:active,paused',
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $result = $this->productService->bulkUpdateStatus(
                $request->input('product_ids'),
                $request->input('status'),
                auth()->id()
            );

            return $this->respondWithSuccess('Products status updated successfully', 200, $result);
        } catch (\Exception $e) {
            Log::error('Error bulk updating product status', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error updating product status: ' . $e->getMessage(), 500);
        }
    }

    // ===== ATTRIBUTE RETRIEVAL =====

    public function getAttributes(Product $product)
    {
        try {
            $product->load(['attributeValues.attribute']);

            $attributes = $product->attributeValues->map(function ($attributeValue) {
                return [
                    'id'           => $attributeValue->attribute->id,
                    'name'         => $attributeValue->attribute->name,
                    'value_type'   => $attributeValue->attribute->value_type ?? 'options',
                    'value' => [
                        'id'             => $attributeValue->id,
                        'name'           => $attributeValue->name,
                        'representation' => $attributeValue->representation,
                        'custom_value'   => $attributeValue->pivot->custom_value ?? null,
                    ],
                ];
            });

            return $this->respondWithSuccess('Product attributes retrieved successfully', 200, $attributes);
        } catch (\Exception $e) {
            Log::error('Error retrieving product attributes', [
                'error'      => $e->getMessage(),
                'product_id' => $product->id ?? null,
                'trace'      => $e->getTraceAsString(),
            ]);
            return $this->respondWithError('Error retrieving product attributes', 500);
        }
    }

    // ===== HOME PAGE PRODUCTS =====

    public function topProducts(Request $request)
    {
        try {
            $products = $this->getRankedProducts(10, 'top', false);
            return $this->respondWithSuccess('Top products retrieved successfully', 200, [
                'products' => ProductListResource::collection($products),
                'count'    => $products->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error retrieving top products', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error retrieving top products: ' . $e->getMessage(), 500);
        }
    }

    public function trendingProducts(Request $request)
    {
        try {
            $products = $this->getRankedProducts(10, 'trending', false);
            return $this->respondWithSuccess('Trending products retrieved successfully', 200, [
                'products' => ProductListResource::collection($products),
                'count'    => $products->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error retrieving trending products', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error retrieving trending products: ' . $e->getMessage(), 500);
        }
    }

    public function featuredProducts(Request $request)
    {
        try {
            $products = $this->getRankedProducts(10, 'top', true);
            return $this->respondWithSuccess('Featured products retrieved successfully', 200, [
                'products' => ProductListResource::collection($products),
                'count'    => $products->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error retrieving featured products', ['error' => $e->getMessage()]);
            return $this->respondWithError('Error retrieving featured products: ' . $e->getMessage(), 500);
        }
    }

    private function getRankedProducts(int $limit, string $mode = 'top', bool $featuredOnly = false)
    {
        $query       = Product::where('status', 'active');
        $salesWindow = now()->subDays(14);

        if ($featuredOnly) {
            $query->where('is_featured', true);
        }

        return $query->select('products.*')
            ->addSelect([
                'overall_rating' => \App\Models\Review::selectRaw(
                    'ROUND(AVG((value_for_money + true_to_description + product_quality + shipping) / 4.0), 2)'
                )
                    ->whereColumn('product_id', 'products.id')
                    ->where('status', 'active')
                    ->whereNull('parent_review_id'),
            ])
            ->with([
                'category',
                'subcategory',
                'images',
                'locations',
                'user' => fn($q) => $q->select('id')->with(['seller' => fn($q) => $q->select('id', 'user_id', 'business_name')]),
            ])
            ->withCount([
                'orderItems as sales_count' => fn($q) => $q->whereHas('order', fn($q) => $q->where('status', '!=', 'cancelled')),
                'reviews as active_reviews_count' => fn($q) => $q->where('status', 'active')->whereNull('parent_review_id'),
            ])
            ->when($mode === 'trending', function ($q) use ($salesWindow) {
                $q->withSum([
                    'orderItems as trending_score' => fn($sq) => $sq
                        ->where('created_at', '>=', $salesWindow)
                        ->whereHas('order', fn($sq) => $sq->where('status', '!=', 'cancelled')),
                ], 'quantity');
            })
            ->orderBy($mode === 'trending' ? 'trending_score' : 'sales_count', 'desc')
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();
    }
}
