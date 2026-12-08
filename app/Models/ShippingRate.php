<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingRate extends Model
{
    protected $fillable = [
        'key', 'name', 'description',
        'price', 'free_above',
        'min_days', 'max_days',
        'is_active', 'sort_order',
    ];

    protected $casts = [
        'price'      => 'decimal:2',
        'free_above' => 'decimal:2',
        'is_active'  => 'boolean',
    ];

    // ===== SCOPES =====

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order');
    }

    // ===== HELPERS =====

    /**
     * Effective cost for a given order subtotal.
     * Returns 0 if the rate has a free_above threshold and the subtotal meets it.
     */
    public function effectivePrice(float $subtotal): float
    {
        if ($this->free_above !== null && $subtotal >= (float) $this->free_above) {
            return 0.0;
        }
        return (float) $this->price;
    }

    /**
     * Human-readable delivery estimate, e.g. "3–5 business days".
     */
    public function deliveryEstimate(): ?string
    {
        if ($this->min_days === null) return null;
        if ($this->min_days === $this->max_days) return "{$this->min_days} business day(s)";
        return "{$this->min_days}–{$this->max_days} business days";
    }

    /**
     * API-friendly array representation.
     */
    public function toApiArray(float $subtotal = 0.0): array
    {
        $effectivePrice = $this->effectivePrice($subtotal);

        return [
            'id'                => $this->key,
            'name'              => $this->name,
            'description'       => $this->description,
            'price'             => $effectivePrice,
            'original_price'    => (float) $this->price,
            'is_free'           => $effectivePrice === 0.0,
            'free_above'        => $this->free_above ? (float) $this->free_above : null,
            'delivery_estimate' => $this->deliveryEstimate(),
        ];
    }

    /**
     * Find an active rate by key, falling back to the config array if the
     * table is unavailable (e.g. before first migration).
     */
    public static function findActive(string $key): ?self
    {
        try {
            return static::where('key', $key)->where('is_active', true)->first();
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * All active rates as API arrays, optionally with effective prices for a subtotal.
     */
    public static function allActive(float $subtotal = 0.0): array
    {
        try {
            $rates = static::active()->get();
            if ($rates->isNotEmpty()) {
                return $rates->map(fn($r) => $r->toApiArray($subtotal))
                    ->values()
                    ->toArray();
            }
        } catch (\Exception $e) {
            // Fall back to config if table doesn't exist yet
        }

        return array_values(config('checkout.shipping_methods', []));
    }
}
