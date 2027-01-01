<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Role;
use App\Models\Seller;
use App\Models\Subcategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RefundsAndPayoutsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
        Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        config(['services.paystack.secret_key' => 'sk_test_dummy']);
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

    public function test_delivered_order_records_seller_earnings_and_payout_lifecycle(): void
    {
        $sellerUser = $this->makeUser('seller');
        $buyer = $this->makeUser('customer');
        $admin = $this->makeUser('admin');

        $seller = Seller::create([
            'user_id' => $sellerUser->id,
            'business_name' => 'Woodcraft',
            'business_address' => '10 Victoria Island',
            'phone_number' => '+2348011111111',
            'kyc_status' => 'approved',
            'kyc_verified_at' => now(),
            'is_verified' => true,
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Woodcraft Ltd',
            'payment_method' => 'bank_transfer',
        ]);
        $seller->forceFill(['phone_verified_at' => now()])->save();

        $cat = Category::create(['name' => 'Furniture', 'slug' => 'furniture']);
        $sub = Subcategory::create(['name' => 'Chairs', 'slug' => 'chairs', 'category_id' => $cat->id]);
        $product = Product::create([
            'name' => 'Oak Chair',
            'slug' => 'oak-chair',
            'description' => 'Solid oak',
            'price' => 10000,
            'subcategory_id' => $sub->id,
            'user_id' => $sellerUser->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 5,
        ]);

        $order = Order::create([
            'user_id' => $buyer->id,
            'order_number' => 'ORD1234567890ABCD',
            'status' => 'shipped',
            'subtotal' => 10000,
            'tax' => 0,
            'shipping_cost' => 1500,
            'shipping_method' => 'standard',
            'total' => 11500,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer',
            'shipping_address' => '1 Road',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '0800',
            'paid_at' => now(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 10000,
            'subtotal' => 10000,
            'product_name' => $product->name,
            'status' => 'shipped',
        ]);

        $this->actingAs($sellerUser, 'sanctum')
            ->putJson("/api/seller/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertOk();

        $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/earnings/summary')
            ->assertOk()
            ->assertJsonPath('data.total_gross', 10000)
            ->assertJsonPath('data.total_fees', 1000)
            ->assertJsonPath('data.pending', 9000)
            ->assertJsonPath('data.available', 0);

        // Buyer confirms delivery -> escrow releases immediately to available
        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/orders/{$order->order_number}/confirm-delivery")
            ->assertOk()
            ->assertJsonPath('data.earnings_released', 1);

        $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/earnings/summary')
            ->assertOk()
            ->assertJsonPath('data.pending', 0)
            ->assertJsonPath('data.available', 9000);

        $payoutRes = $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/payouts', ['amount' => 5000])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'pending');

        $payoutId = $payoutRes->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/payouts/pending')
            ->assertOk()
            ->assertJsonCount(1, 'data.payouts');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/payouts/{$payoutId}/process")
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/payouts/{$payoutId}/complete")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/earnings/summary')
            ->assertOk()
            ->assertJsonPath('data.paid_out', 5000)
            ->assertJsonPath('data.available', 4000);
    }

    public function test_buyer_refund_request_and_admin_approval_restores_stock(): void
    {
        Http::fake([
            'https://api.paystack.co/refund' => Http::response([
                'status' => true,
                'message' => 'Refund has been queued for processing',
                'data' => ['id' => 98765],
            ], 200),
        ]);

        $sellerUser = $this->makeUser('seller');
        $buyer = $this->makeUser('customer');
        $admin = $this->makeUser('admin');

        $cat = Category::create(['name' => 'Decor', 'slug' => 'decor']);
        $sub = Subcategory::create(['name' => 'Vases', 'slug' => 'vases', 'category_id' => $cat->id]);
        $product = Product::create([
            'name' => 'Ceramic Vase',
            'slug' => 'ceramic-vase',
            'description' => 'Vase',
            'price' => 5000,
            'subcategory_id' => $sub->id,
            'user_id' => $sellerUser->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 3,
        ]);

        $order = Order::create([
            'user_id' => $buyer->id,
            'order_number' => 'ORD1234567890EFGH',
            'status' => 'pending',
            'subtotal' => 5000,
            'tax' => 0,
            'shipping_cost' => 1500,
            'shipping_method' => 'standard',
            'total' => 6500,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer',
            'shipping_address' => '1 Road',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '0800',
            'paid_at' => now(),
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 2,
            'price' => 5000,
            'subtotal' => 10000,
            'product_name' => $product->name,
            'status' => 'pending',
        ]);

        Payment::create([
            'order_id' => $order->id,
            'user_id' => $buyer->id,
            'provider' => 'paystack',
            'reference' => 'KAF-' . $order->order_number . '-TEST1234',
            'amount_minor' => 650000,
            'currency' => 'NGN',
            'status' => 'success',
            'paid_at' => now(),
        ]);

        $refundRes = $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/orders/{$order->order_number}/refund", ['reason' => 'Ordered wrong item'])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'pending');

        $refundId = $refundRes->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/refunds/{$refundId}/approve")
            ->assertOk()
            ->assertJsonPath('data.status', 'processed')
            ->assertJsonPath('data.paystack_refund_id', '98765');

        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(5, $product->fresh()->stock_quantity);
    }
}
