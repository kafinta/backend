<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Attribute extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'value_type',
        'is_variant_generator',
        'help_text',
        'sort_order',
    ];

    protected $casts = [
        'is_variant_generator' => 'boolean',
        // value_type is an enum string — no special cast needed
    ];

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($attribute) {
            $baseSlug = \Illuminate\Support\Str::slug($attribute->name);
            $slug     = $baseSlug;
            $i        = 2;
            while (self::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $i;
                $i++;
            }
            $attribute->slug = $slug;
        });
    }

    public function values()
    {
        return $this->hasMany(AttributeValue::class);
    }

    public function subcategories()
    {
        return $this->belongsToMany(Subcategory::class, 'subcategory_attributes')
            ->withPivot('is_required', 'is_filterable', 'display_order', 'sort_order', 'help_text')
            ->withTimestamps();
    }

    public function scopeVariantGenerators($query)
    {
        return $query->where('is_variant_generator', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }

    /**
     * Whether this attribute accepts free-form input (number or text),
     * as opposed to a fixed set of option values.
     */
    public function acceptsCustomValue(): bool
    {
        return in_array($this->value_type, ['number', 'text']);
    }

    public function getCachedValuesForSubcategory(Subcategory $subcategory)
    {
        $cacheKey = "attribute_{$this->id}_subcategory_{$subcategory->id}_values";

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($subcategory) {
            return $this->values()
                ->whereHas('subcategories', function ($query) use ($subcategory) {
                    $query->where('subcategories.id', $subcategory->id);
                })
                ->get();
        });
    }

    public function validateValuesForSubcategory(Subcategory $subcategory, array $valueIds)
    {
        $validValues   = $this->getCachedValuesForSubcategory($subcategory);
        $invalidValues = collect($valueIds)->diff($validValues->pluck('id'));

        if ($invalidValues->isNotEmpty()) {
            \Log::error('Invalid attribute values', [
                'subcategory_id' => $subcategory->id,
                'attribute_id'   => $this->id,
                'invalid_values' => $invalidValues->toArray(),
                'valid_values'   => $validValues->pluck('id')->toArray(),
            ]);

            throw new \InvalidArgumentException(
                "Invalid values for subcategory. Attribute: {$this->name}, Invalid values: " . $invalidValues->implode(', ')
            );
        }

        return true;
    }
}
