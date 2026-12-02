<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Location extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'image_path',
    ];

    protected static function boot()
    {
        parent::boot();
        static::creating(function ($location) {
            $baseSlug = \Illuminate\Support\Str::slug($location->name);
            $slug     = $baseSlug;
            $i        = 2;
            while (self::where('slug', $slug)->exists()) {
                $slug = $baseSlug . '-' . $i;
                $i++;
            }
            $location->slug = $slug;
        });
    }

    /**
     * Products tagged to this room (many-to-many via product_locations pivot).
     */
    public function products()
    {
        return $this->belongsToMany(Product::class, 'product_locations')->withTimestamps();
    }

    /**
     * Editorial metadata — which subcategories are typically found in this room.
     * No longer used as a query gate; kept for admin tooling / seeding context.
     */
    public function subcategories()
    {
        return $this->belongsToMany(Subcategory::class, 'location_subcategory')->withTimestamps();
    }
}
