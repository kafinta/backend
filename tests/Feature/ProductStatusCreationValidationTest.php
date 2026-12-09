<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Role;
use App\Models\Subcategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductStatusCreationValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_creation_rejects_inactive_status(): void
    {
        $role = Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        $seller = User::create([
            'username' => 'seller_' . uniqid(),
            'email' => 'seller_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
        ]);
        $seller->roles()->attach($role->id);

        $category = Category::create(['name' => 'Category']);
        $subcategory = Subcategory::create([
            'name' => 'Subcategory',
            'category_id' => $category->id,
        ]);

        $this->actingAs($seller, 'sanctum')
            ->postJson('/api/products/basic-info', [
                'name' => 'Test product',
                'description' => 'Test description',
                'price' => 100,
                'subcategory_id' => $subcategory->id,
                'status' => 'inactive',
                'manage_stock' => true,
                'stock_quantity' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['message' => ['status']]);
    }
}
