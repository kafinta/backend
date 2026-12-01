<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ShippingRateSeeder extends Seeder
{
    public function run(): void
    {
        $rates = [
            [
                'key'         => 'standard',
                'name'        => 'Standard Delivery',
                'description' => 'Delivery in 3–5 business days',
                'price'       => 1500.00,
                'free_above'  => null,
                'min_days'    => 3,
                'max_days'    => 5,
                'is_active'   => true,
                'sort_order'  => 1,
            ],
            [
                'key'         => 'express',
                'name'        => 'Express Delivery',
                'description' => 'Priority delivery in 1–2 business days',
                'price'       => 3500.00,
                'free_above'  => null,
                'min_days'    => 1,
                'max_days'    => 2,
                'is_active'   => true,
                'sort_order'  => 2,
            ],
            [
                'key'         => 'free',
                'name'        => 'Free Delivery',
                'description' => 'Standard free delivery in 5–7 business days',
                'price'       => 0.00,
                'free_above'  => null,
                'min_days'    => 5,
                'max_days'    => 7,
                'is_active'   => true,
                'sort_order'  => 3,
            ],
        ];

        foreach ($rates as $rate) {
            DB::table('shipping_rates')->updateOrInsert(
                ['key' => $rate['key']],
                array_merge($rate, [
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
            );
        }
    }
}
