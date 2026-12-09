<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Subcategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ProductImageLimitTest extends TestCase
{
    use RefreshDatabase;

    private function makeSeller(): User
    {
        $role = Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        $seller = User::create([
            'username' => 'seller_' . uniqid(),
            'email' => 'seller_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
        ]);
        $seller->roles()->attach($role->id);

        return $seller;
    }

    private function makeProduct(User $seller, int $imageCount): Product
    {
        $category = Category::create(['name' => 'Category']);
        $subcategory = Subcategory::create([
            'name' => 'Subcategory',
            'category_id' => $category->id,
        ]);
        $product = Product::create([
            'name' => 'Test product',
            'slug' => 'test-product-' . uniqid(),
            'description' => 'Test description',
            'price' => 100,
            'subcategory_id' => $subcategory->id,
            'user_id' => $seller->id,
            'status' => 'draft',
            'manage_stock' => true,
            'stock_quantity' => 1,
        ]);

        for ($i = 0; $i < $imageCount; $i++) {
            $product->images()->create(['path' => "products/image-{$i}.jpg"]);
        }

        return $product;
    }

    public function test_product_creation_rejects_more_than_ten_images(): void
    {
        $seller = $this->makeSeller();
        $category = Category::create(['name' => 'Creation category']);
        $subcategory = Subcategory::create([
            'name' => 'Creation subcategory',
            'category_id' => $category->id,
        ]);
        $images = [];
        for ($i = 0; $i < 11; $i++) {
            $images[] = UploadedFile::fake()->image("image-{$i}.jpg");
        }

        $this->actingAs($seller, 'sanctum')
            ->post('/api/products/basic-info', [
                'name' => 'New product',
                'description' => 'Test description',
                'price' => 100,
                'subcategory_id' => $subcategory->id,
                'manage_stock' => true,
                'stock_quantity' => 1,
                'images' => $images,
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('products', ['name' => 'New product']);
    }

    public function test_product_update_counts_existing_images_before_accepting_uploads(): void
    {
        $seller = $this->makeSeller();
        $product = $this->makeProduct($seller, 9);
        $images = [
            UploadedFile::fake()->image('image-a.jpg'),
            UploadedFile::fake()->image('image-b.jpg'),
        ];

        $this->actingAs($seller, 'sanctum')
            ->put("/api/products/{$product->id}/basic-info", ['images' => $images])
            ->assertStatus(422);

        $this->assertCount(9, $product->images()->get());
    }

    public function test_direct_upload_rejects_images_above_the_product_limit(): void
    {
        $seller = $this->makeSeller();
        $product = $this->makeProduct($seller, 10);

        $this->actingAs($seller, 'sanctum')
            ->post("/api/products/{$product->id}/images", [
                'images' => [UploadedFile::fake()->image('extra.jpg')],
            ])
            ->assertStatus(422);

        $this->assertCount(10, $product->images()->get());
    }
}
