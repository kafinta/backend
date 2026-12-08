<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ShippingRate;
use Tests\TestCase;

class PricingAndShippingTest extends TestCase
{
    public function test_shipping_rate_applies_free_above_threshold(): void
    {
        $rate = new ShippingRate([
            'key' => 'standard',
            'name' => 'Standard',
            'price' => 1500,
            'free_above' => 50000,
        ]);

        $this->assertSame(1500.0, $rate->effectivePrice(20000));
        $this->assertSame(0.0, $rate->effectivePrice(50000));
        $this->assertSame(0.0, $rate->effectivePrice(75000));
    }

    public function test_product_discount_math_handles_percent_and_fixed(): void
    {
        $percentProduct = new Product([
            'price' => 10000,
            'discount_type' => 'percent',
            'discount_value' => 25,
        ]);

        $this->assertSame(2500.0, $percentProduct->getDiscountAmount());
        $this->assertSame(7500.0, $percentProduct->getDiscountedPrice());

        $fixedProduct = new Product([
            'price' => 10000,
            'discount_type' => 'fixed',
            'discount_value' => 12000,
        ]);

        $this->assertSame(0.0, $fixedProduct->getDiscountedPrice());
    }
}
