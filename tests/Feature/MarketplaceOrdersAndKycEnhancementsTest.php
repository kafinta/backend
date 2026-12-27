<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Location;
use App\Models\Notification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Review;
use App\Models\Role;
use App\Models\Seller;
use App\Models\Subcategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MarketplaceOrdersAndKycEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
        Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
    }

    private function makeUser(string $roleSlug): User
    {
        $user = User::create([
            'username' => 'u_' . uniqid(),
            'email' => 'u_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
        ]);
        $user->roles()->attach(Role::where('slug', $roleSlug)->firstOrFail()->id);
        return $user;
    }

    public function test_unpaid_order_expiry_command_cancels_expired_orders_and_restocks(): void
    {
        $seller = $this->makeUser('seller');
        $buyer = $this->makeUser('customer');
        $cat = Category::create(['name' => 'Cat', 'slug' => 'cat-' . uniqid()]);
        $sub = Subcategory::create(['name' => 'Sub', 'slug' => 'sub-' . uniqid(), 'category_id' => $cat->id]);
        $product = Product::create([
            'name' => 'Dining Table',
            'slug' => 'dining-table',
            'description' => 'Oak table',
            'price' => 50000,
            'subcategory_id' => $sub->id,
            'user_id' => $seller->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 3,
        ]);

        $expiredOrder = Order::create([
            'user_id' => $buyer->id,
            'order_number' => 'ORD1234567890EXP1',
            'status' => 'pending',
            'subtotal' => 50000,
            'tax' => 0,
            'shipping_cost' => 1500,
            'shipping_method' => 'standard',
            'total' => 51500,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer',
            'shipping_address' => '1 Road',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '+2348000000000',
            'paid_at' => null,
        ]);
        Order::whereKey($expiredOrder->id)->update(['created_at' => now()->subMinutes(45)]);

        OrderItem::create([
            'order_id' => $expiredOrder->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 50000,
            'subtotal' => 100000,
            'product_name' => $product->name,
            'status' => 'pending',
        ]);

        $paidOrder = Order::create([
            'user_id' => $buyer->id,
            'order_number' => 'ORD1234567890PAID',
            'status' => 'pending',
            'subtotal' => 50000,
            'tax' => 0,
            'shipping_cost' => 1500,
            'shipping_method' => 'standard',
            'total' => 51500,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer',
            'shipping_address' => '1 Road',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '+2348000000000',
            'paid_at' => now()->subMinutes(45),
        ]);
        Order::whereKey($paidOrder->id)->update(['created_at' => now()->subMinutes(45)]);

        $this->artisan('orders:expire-unpaid --minutes=30')->assertExitCode(0);

        $this->assertSame('cancelled', $expiredOrder->fresh()->status);
        $this->assertSame('pending', $paidOrder->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock_quantity);
    }

    public function test_marketplace_list_exposes_ratings_sales_filterable_ranking_and_discount_price_filter(): void
    {
        $seller = $this->makeUser('seller');
        $buyer = $this->makeUser('customer');
        $cat = Category::create(['name' => 'Furniture', 'slug' => 'furniture-' . uniqid()]);
        $sub = Subcategory::create(['name' => 'Sofas', 'slug' => 'sofas-' . uniqid(), 'category_id' => $cat->id]);
        $room = Location::create(['name' => 'Living Room', 'slug' => 'living-room-' . uniqid()]);

        $discounted = Product::create([
            'name' => 'Discounted Sofa',
            'slug' => 'discounted-sofa',
            'description' => 'Sofa',
            'price' => 20000,
            'discount_type' => 'percent',
            'discount_value' => 50,
            'subcategory_id' => $sub->id,
            'user_id' => $seller->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 10,
        ]);
        $discounted->locations()->attach($room->id);

        $popular = Product::create([
            'name' => 'Popular Sofa',
            'slug' => 'popular-sofa',
            'description' => 'Sofa',
            'price' => 15000,
            'subcategory_id' => $sub->id,
            'user_id' => $seller->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 10,
        ]);
        $popular->locations()->attach($room->id);

        $order = Order::create([
            'user_id' => $buyer->id,
            'order_number' => 'ORD1234567890MKT1',
            'status' => 'delivered',
            'subtotal' => 30000,
            'tax' => 0,
            'shipping_cost' => 0,
            'shipping_method' => 'free',
            'total' => 30000,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer',
            'shipping_address' => '1 Road',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '+2348000000000',
            'paid_at' => now(),
            'delivered_at' => now(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $popular->id,
            'quantity' => 2,
            'price' => 15000,
            'subtotal' => 30000,
            'product_name' => $popular->name,
            'status' => 'delivered',
        ]);

        Review::create([
            'product_id' => $popular->id,
            'user_id' => $buyer->id,
            'value_for_money' => 5,
            'true_to_description' => 4,
            'product_quality' => 5,
            'shipping' => 4,
            'comment' => 'Great sofa!',
            'status' => 'active',
        ]);

        // Discounted price is 10,000, so max_price=12000 must match Discounted Sofa
        $filtered = $this->getJson("/api/products?location_id={$room->id}&max_price=12000")
            ->assertOk()
            ->json('data.products');

        $this->assertCount(1, $filtered);
        $this->assertSame('Discounted Sofa', $filtered[0]['name']);

        // sort_by=top with location filter puts Popular Sofa first with rating & sales_count
        $ranked = $this->getJson("/api/products?location_id={$room->id}&sort_by=top")
            ->assertOk()
            ->json('data.products');

        $this->assertSame('Popular Sofa', $ranked[0]['name']);
        $this->assertSame(1, $ranked[0]['sales_count']);
        $this->assertSame(1, $ranked[0]['active_reviews_count']);
        $this->assertEquals(4.5, $ranked[0]['overall_rating']);
    }

    public function test_reviews_derive_verified_purchase_and_normalize_images_and_load_latest_reviews(): void
    {
        $seller = $this->makeUser('seller');
        $verifiedBuyer = $this->makeUser('customer');
        $otherUser = $this->makeUser('customer');
        $cat = Category::create(['name' => 'Lighting', 'slug' => 'lighting-' . uniqid()]);
        $sub = Subcategory::create(['name' => 'Lamps', 'slug' => 'lamps-' . uniqid(), 'category_id' => $cat->id]);
        $product = Product::create([
            'name' => 'Brass Lamp',
            'slug' => 'brass-lamp',
            'description' => 'Warm lamp',
            'price' => 8000,
            'subcategory_id' => $sub->id,
            'user_id' => $seller->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 10,
        ]);

        $order = Order::create([
            'user_id' => $verifiedBuyer->id,
            'order_number' => 'ORD1234567890REV1',
            'status' => 'delivered',
            'subtotal' => 8000,
            'tax' => 0,
            'shipping_cost' => 0,
            'shipping_method' => 'free',
            'total' => 8000,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer',
            'shipping_address' => '1 Road',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '+2348000000000',
            'paid_at' => now(),
            'delivered_at' => now(),
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 8000,
            'subtotal' => 8000,
            'product_name' => $product->name,
            'status' => 'delivered',
        ]);

        Review::create([
            'product_id' => $product->id,
            'user_id' => $verifiedBuyer->id,
            'value_for_money' => 5,
            'true_to_description' => 5,
            'product_quality' => 5,
            'shipping' => 5,
            'comment' => 'Verified!',
            'images' => null,
            'status' => 'active',
        ]);

        Review::create([
            'product_id' => $product->id,
            'user_id' => $otherUser->id,
            'value_for_money' => 3,
            'true_to_description' => 3,
            'product_quality' => 3,
            'shipping' => 3,
            'comment' => 'Unverified!',
            'images' => ['https://example.com/a.jpg'],
            'status' => 'active',
        ]);

        $reviews = $this->getJson("/api/products/{$product->id}/reviews")
            ->assertOk()
            ->json('reviews');

        $verified = collect($reviews)->firstWhere('comment', 'Verified!');
        $unverified = collect($reviews)->firstWhere('comment', 'Unverified!');

        $this->assertTrue($verified['verified_purchase']);
        $this->assertSame([], $verified['images']);
        $this->assertFalse($unverified['verified_purchase']);
        $this->assertSame(['https://example.com/a.jpg'], $unverified['images']);

        $detail = $this->getJson("/api/products/{$product->id}")
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $detail['latest_reviews']);
        $this->assertSame(2, $detail['review_summary']['review_count']);
    }

    public function test_stock_adjustments_trigger_low_stock_and_out_of_stock_notifications(): void
    {
        $seller = $this->makeUser('seller');
        $cat = Category::create(['name' => 'Decor', 'slug' => 'decor-' . uniqid()]);
        $sub = Subcategory::create(['name' => 'Rugs', 'slug' => 'rugs-' . uniqid(), 'category_id' => $cat->id]);
        $product = Product::create([
            'name' => 'Wool Rug',
            'slug' => 'wool-rug',
            'description' => 'Handwoven rug',
            'price' => 25000,
            'subcategory_id' => $sub->id,
            'user_id' => $seller->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 7,
        ]);

        $this->actingAs($seller, 'sanctum')
            ->postJson("/api/inventory/products/{$product->id}/adjust", ['quantity' => -3])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $seller->id,
            'type' => Notification::TYPE_PRODUCT_LOW_STOCK,
        ]);

        $this->actingAs($seller, 'sanctum')
            ->postJson("/api/inventory/products/{$product->id}/adjust", ['quantity' => -4])
            ->assertOk();

        $this->assertDatabaseHas('notifications', [
            'user_id' => $seller->id,
            'type' => Notification::TYPE_PRODUCT_OUT_OF_STOCK,
        ]);
    }

    public function test_kyc_persists_two_documents_and_phone_validates_format(): void
    {
        Storage::fake('local');
        $sellerUser = $this->makeUser('seller');

        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => 'not-a-phone!',
                'verification_code' => '123456',
            ])
            ->assertStatus(422);

        $front = UploadedFile::fake()->image('front.jpg');
        $back = UploadedFile::fake()->image('back.jpg');

        $this->actingAs($sellerUser, 'sanctum')
            ->post('/api/seller/verify-kyc', [
                'id_type' => 'national_id',
                'id_number' => 'NIN12345',
                'id_document' => [$front, $back],
            ])
            ->assertOk();

        $seller = Seller::where('user_id', $sellerUser->id)->firstOrFail();
        $this->assertCount(2, $seller->id_documents);
        $this->assertSame($seller->id_documents[0], $seller->id_document);

        $this->actingAs($sellerUser, 'sanctum')
            ->get("/api/sellers/{$seller->id}/document?index=1")
            ->assertOk();
    }

    public function test_seller_profile_aligns_business_category_with_categories(): void
    {
        $sellerUser = $this->makeUser('customer');
        $category = Category::create(['name' => 'Furniture', 'slug' => 'furniture']);

        // Reject arbitrary free-text categories not in /api/categories
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-profile', [
                'business_name' => 'Studio Uno',
                'business_address' => '10 Broad Street',
                'business_category' => 'Random Unlisted Category',
            ])
            ->assertStatus(422);

        // Accept canonical business_category_id and sync string display name
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-profile', [
                'business_name' => 'Studio Uno',
                'business_address' => '10 Broad Street',
                'business_category_id' => $category->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.seller.business_category_id', $category->id)
            ->assertJsonPath('data.seller.business_category', 'Furniture')
            ->assertJsonPath('data.seller.category.id', $category->id);

        // Also accept legacy string name/slug matching an existing Category
        $lighting = Category::create(['name' => 'Lighting', 'slug' => 'lighting']);
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-profile', [
                'business_name' => 'Studio Uno',
                'business_address' => '10 Broad Street',
                'business_category' => 'lighting',
            ])
            ->assertOk()
            ->assertJsonPath('data.seller.business_category_id', $lighting->id)
            ->assertJsonPath('data.seller.business_category', 'Lighting');
    }
}
