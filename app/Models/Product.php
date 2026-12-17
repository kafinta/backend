<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'price',
        'subcategory_id',
        'user_id',
        'status',
        'denial_reason',
        'is_featured',
        // Inventory fields
        'stock_quantity',
        'manage_stock',
        // Discount fields
        'discount_type',
        'discount_value',
        'discount_start',
        'discount_end',
    ];

    /**
     * Validation rules for product creation/update.
     * location_ids is optional and accepts an array of location IDs.
     */
    public static function getValidationRules(?int $productId = null): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('products')->where(function ($query) {
                    return $query->where('user_id', auth()->id());
                })->ignore($productId)
            ],
            'description'    => 'required|string',
            'price'          => 'required|numeric|min:0',
            'subcategory_id' => 'required|exists:subcategories,id',
            'location_ids'   => 'nullable|array',
            'location_ids.*' => 'integer|exists:locations,id',
        ];
    }

    protected $casts = [
        'price'          => 'decimal:2',
        'is_active'      => 'boolean',
        'is_featured'    => 'boolean',
        'manage_stock'   => 'boolean',
        'discount_value' => 'decimal:2',
        'discount_start' => 'datetime',
        'discount_end'   => 'datetime',
    ];

    // ===== RELATIONSHIPS =====

    public function subcategory()
    {
        return $this->belongsTo(Subcategory::class);
    }

    public function category()
    {
        return $this->hasOneThrough(
            \App\Models\Category::class,
            \App\Models\Subcategory::class,
            'id',           // FK on subcategories
            'id',           // FK on categories
            'subcategory_id', // local key on products
            'category_id'   // local key on subcategories
        );
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function images()
    {
        return $this->morphMany(Image::class, 'imageable');
    }

    /**
     * Many-to-many room tagging (replaces the old location_id FK).
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'product_locations')->withTimestamps();
    }

    public function variants()
    {
        return $this->hasMany(Variant::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function attributeValues()
    {
        return $this->belongsToMany(AttributeValue::class, 'product_attribute_values')
            ->withPivot('attribute_id', 'custom_value')
            ->withTimestamps();
    }

    public function attributes()
    {
        return $this->belongsToMany(Attribute::class, 'product_attributes')
            ->withTimestamps();
    }

    // ===== ATTRIBUTE HELPERS =====

    public function syncAttributesFromSubcategory()
    {
        $subcategoryAttributes = $this->subcategory->attributes()
            ->select('attributes.*')
            ->with(['values' => function ($query) {
                $query->select('attribute_values.*');
            }])
            ->get();

        $this->attributes()->sync($subcategoryAttributes->pluck('id'));

        return $this;
    }

    public function setAttributeValues(array $attributeValues)
    {
        \Log::info('Setting attribute values', [
            'product_id'       => $this->id,
            'subcategory_id'   => $this->subcategory_id,
            'attribute_values' => $attributeValues,
        ]);

        $this->attributeValues()->sync($attributeValues);

        \Log::info('Successfully synced attribute values', [
            'product_id'    => $this->id,
            'synced_values' => $attributeValues,
        ]);

        return $this;
    }

    // ===== SCOPES =====

    public function scopeActive($query)         { return $query->where('status', 'active'); }
    public function scopeFeatured($query)        { return $query->where('is_featured', true); }
    public function scopeDraft($query)           { return $query->where('status', 'draft'); }
    public function scopePaused($query)          { return $query->where('status', 'paused'); }
    public function scopeDenied($query)          { return $query->where('status', 'denied'); }
    public function scopeOutOfStock($query)      { return $query->where('status', 'out_of_stock'); }
    public function scopeByStatus($query, $status) { return $query->where('status', $status); }

    // ===== PUBLISHABILITY =====

    public function isPublishable()
    {
        return $this->name &&
               $this->description &&
               $this->price > 0 &&
               $this->subcategory_id &&
               $this->images()->exists();
        // locations are optional — an untagged product is still publishable
    }

    // ===== VARIANT GENERATION =====

    public function generateVariants()
    {
        $variantAttributes = $this->subcategory
            ->attributes()
            ->where('is_variant_generator', true)
            ->with('values')
            ->get();

        $combinations      = $this->generateAttributeCombinations($variantAttributes);
        $generatedVariants = [];

        foreach ($combinations as $combination) {
            $generatedVariants[] = $this->createVariantFromCombination($combination);
        }

        return $generatedVariants;
    }

    private function generateAttributeCombinations($variantAttributes)
    {
        if ($variantAttributes->isEmpty()) {
            return [];
        }

        $combinations = $variantAttributes->first()->values;

        $variantAttributes->slice(1)->each(function ($attribute) use (&$combinations) {
            $newCombinations = collect();
            $combinations->each(function ($existingCombination) use ($attribute, &$newCombinations) {
                $attribute->values->each(function ($value) use ($existingCombination, &$newCombinations) {
                    $newCombination = is_array($existingCombination)
                        ? array_merge($existingCombination, [$value])
                        : [$existingCombination, $value];
                    $newCombinations->push($newCombination);
                });
            });
            $combinations = $newCombinations;
        });

        return $combinations;
    }

    private function createVariantFromCombination($combination)
    {
        $basePrice       = $this->price;
        $priceAdjustment = collect($combination)->sum('price_adjustment');
        $skuModifiers    = collect($combination)->map(fn($v) => $v->sku_modifier ?? $v->value)->implode('-');
        $sku             = "{$this->id}-{$skuModifiers}";

        $variant = $this->variants()->create([
            'name'  => $this->generateVariantName($combination),
            'sku'   => $sku,
            'price' => $basePrice + $priceAdjustment,
            'stock' => $this->calculateVariantStock($combination),
        ]);

        $variant->attributeValues()->attach(collect($combination)->pluck('id'));

        return $variant;
    }

    private function generateVariantName($combination)
    {
        return collect($combination)->map(fn($v) => $v->display_value ?? $v->value)->implode(' ');
    }

    private function calculateVariantStock($combination)
    {
        return max(0, collect($combination)->sum('stock_adjustment') ?? $this->default_stock);
    }

    // ===== INVENTORY =====

    public function isInStock($quantity = 1)
    {
        return !$this->manage_stock || $this->stock_quantity >= $quantity;
    }

    public function adjustStock($quantity, $reason = 'Manual adjustment')
    {
        if (!$this->manage_stock) return true;

        $previousStock  = $this->stock_quantity;
        $this->stock_quantity = max(0, $this->stock_quantity + $quantity);
        $previousStatus = $this->status;

        if ($previousStock <= 0 && $this->stock_quantity > 0 && $this->status === 'out_of_stock') {
            $this->status = 'active';
        }

        if ($this->stock_quantity <= 0 && $this->status === 'active') {
            $this->status = 'out_of_stock';
        }

        $this->save();

        \Log::info('Stock adjusted', [
            'product_id'     => $this->id,
            'previous_stock' => $previousStock,
            'adjustment'     => $quantity,
            'new_stock'      => $this->stock_quantity,
            'reason'         => $reason,
            'status_changed' => $previousStatus !== $this->status ? "from {$previousStatus} to {$this->status}" : 'no change',
        ]);

        return true;
    }

    public function reduceStock($quantity, $reason = 'Order fulfillment')
    {
        if (!$this->manage_stock) return true;

        $updated = self::where('id', $this->id)
            ->where('stock_quantity', '>=', $quantity)
            ->decrement('stock_quantity', $quantity);

        if (!$updated) {
            throw new \Exception(
                "Insufficient stock. Available: {$this->fresh()->stock_quantity}, Requested: {$quantity}"
            );
        }

        $this->refresh();

        $previousStatus = $this->status;
        if ($this->stock_quantity <= 0 && $this->status === 'active') {
            $this->status = 'out_of_stock';
            $this->save();
        }

        \Log::info('Stock reduced (atomic)', [
            'product_id'      => $this->id,
            'quantity_reduced' => $quantity,
            'new_stock'       => $this->stock_quantity,
            'reason'          => $reason,
            'status_changed'  => $previousStatus !== $this->status ? "from {$previousStatus} to {$this->status}" : 'no change',
        ]);

        return true;
    }

    public function isOutOfStock()
    {
        return $this->manage_stock && $this->stock_quantity <= 0;
    }

    // ===== DISCOUNTS =====

    public function hasActiveDiscount()
    {
        if (!$this->discount_type || !$this->discount_value) return false;
        $now = now();
        if ($this->discount_start && $now->lt($this->discount_start)) return false;
        if ($this->discount_end   && $now->gt($this->discount_end))   return false;
        return true;
    }

    public function getDiscountedPrice()
    {
        if (!$this->hasActiveDiscount()) return (float) $this->price;
        if ($this->discount_type === 'percent') {
            return (float) max(0, $this->price - ($this->discount_value / 100) * $this->price);
        }
        if ($this->discount_type === 'fixed') {
            return (float) max(0, $this->price - $this->discount_value);
        }
        return (float) $this->price;
    }

    public function getDiscountAmount()
    {
        if (!$this->hasActiveDiscount()) return 0.0;
        return (float) ($this->price - $this->getDiscountedPrice());
    }

    // ===== DRAFT PROGRESS =====

    public function getCompletionStatus()
    {
        return [
            'basic_info' => $this->hasBasicInfo(),
            'attributes' => $this->hasAttributes(),
            'images'     => $this->hasImages(),
        ];
    }

    public function getNextStep()
    {
        if (!$this->hasBasicInfo())   return 'basic_info';
        if (!$this->hasAttributes())  return 'attributes';
        if (!$this->hasImages())      return 'images';
        return 'publish';
    }

    public function getProgressPercentage()
    {
        $status = $this->getCompletionStatus();
        return round((array_sum($status) / count($status)) * 100);
    }

    public function hasBasicInfo()
    {
        return !empty($this->name) &&
               !empty($this->description) &&
               !empty($this->price) &&
               !empty($this->subcategory_id);
    }

    public function hasAttributes()
    {
        if (!$this->relationLoaded('attributeValues')) {
            $this->load('attributeValues');
        }
        return $this->attributeValues->count() > 0;
    }

    public function hasImages()
    {
        if (!$this->relationLoaded('images')) {
            $this->load('images');
        }
        return $this->images->count() > 0;
    }

    public function getConversionRate()
    {
        $views  = $this->views ?? 0;
        $orders = $this->orders_count ?? 0;
        if ($views === 0) return '0.00';
        return number_format(($orders / $views) * 100, 2);
    }

    // ===== REVIEWS =====

    public function reviews()
    {
        return $this->hasMany(\App\Models\Review::class);
    }

    public function getAverageValueForMoneyAttribute()
    {
        return round($this->reviews()->where('status', 'active')->avg('value_for_money'), 2);
    }

    public function getAverageTrueToDescriptionAttribute()
    {
        return round($this->reviews()->where('status', 'active')->avg('true_to_description'), 2);
    }

    public function getAverageProductQualityAttribute()
    {
        return round($this->reviews()->where('status', 'active')->avg('product_quality'), 2);
    }

    public function getAverageShippingAttribute()
    {
        return round($this->reviews()->where('status', 'active')->avg('shipping'), 2);
    }

    public function getOverallRatingAttribute()
    {
        if (array_key_exists('overall_rating', $this->attributes)) {
            return $this->attributes['overall_rating'] !== null
                ? round((float) $this->attributes['overall_rating'], 2)
                : null;
        }

        $reviews = $this->reviews()->where('status', 'active')->whereNull('parent_review_id')->get();
        $averages = $reviews->map(function ($review) {
            $sum = $review->value_for_money + $review->true_to_description + $review->product_quality + $review->shipping;
            return ($sum > 0) ? $sum / 4 : null;
        })->filter();
        if ($averages->count() === 0) return null;
        return round($averages->avg(), 2);
    }
}
