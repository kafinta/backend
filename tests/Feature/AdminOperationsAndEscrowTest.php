<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Review;
use App\Models\Role;
use App\Models\Seller;
use App\Models\SellerEarning;
use App\Models\Subcategory;
use App\Models\User;
use App\Services\PayoutService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AdminOperationsAndEscrowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        config([
            'services.paystack.secret_key' => 'sk_test_dummy',
            'checkout.escrow_hold_hours' => 48,
            'checkout.auto_payouts' => false,
        ]);
    }

    private function makeUser(string $roleSlug, array $directPermissions = []): User
    {
        $user = User::create([
            'username' => 'u_' . uniqid(),
            'email' => 'u_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
        ]);
        $user->forceFill(['email_verified_at' => now(), 'is_active' => true])->save();
        $user->roles()->attach(Role::where('slug', $roleSlug)->firstOrFail()->id);

        if (!empty($directPermissions)) {
            $ids = Permission::whereIn('slug', $directPermissions)->pluck('id')->all();
            $user->directPermissions()->sync($ids);
        }

        return $user;
    }

    private function makeOrderFixture(User $buyer, User $sellerUser): array
    {
        $seller = Seller::create([
            'user_id' => $sellerUser->id,
            'business_name' => 'Studio Escrow',
            'business_address' => '1 Lagos Road',
            'phone_number' => '+2348011112222',
            'kyc_status' => 'approved',
            'kyc_verified_at' => now(),
            'is_verified' => true,
            'bank_name' => 'GTBank',
            'bank_code' => '058',
            'bank_account_number' => '0123456789',
            'bank_account_name' => 'Studio Escrow Ltd',
            'payment_method' => 'bank_transfer',
        ]);
        $seller->forceFill(['phone_verified_at' => now()])->save();

        $cat = Category::create(['name' => 'Furniture ' . uniqid(), 'slug' => 'furn-' . uniqid()]);
        $sub = Subcategory::create(['name' => 'Chairs ' . uniqid(), 'slug' => 'chr-' . uniqid(), 'category_id' => $cat->id]);
        $product = Product::create([
            'name' => 'Escrow Chair',
            'slug' => 'escrow-chair-' . uniqid(),
            'description' => 'Solid wood chair',
            'price' => 20000,
            'subcategory_id' => $sub->id,
            'user_id' => $sellerUser->id,
            'status' => 'active',
            'manage_stock' => true,
            'stock_quantity' => 5,
        ]);

        $order = Order::create([
            'user_id' => $buyer->id,
            'order_number' => 'ORD' . strtoupper(substr(uniqid(), -14)),
            'status' => 'delivered',
            'subtotal' => 20000,
            'tax' => 0,
            'shipping_cost' => 1500,
            'shipping_method' => 'standard',
            'total' => 21500,
            'currency' => 'NGN',
            'shipping_name' => 'Buyer Name',
            'shipping_address' => '10 Street',
            'shipping_city' => 'Lagos',
            'shipping_state' => 'Lagos',
            'shipping_postal_code' => '100001',
            'shipping_country' => 'Nigeria',
            'shipping_phone' => '+2348000000000',
            'paid_at' => now(),
            'delivered_at' => now(),
        ]);
        // Normalize order_number length to match ORD[A-Z0-9]{14}
        $order->update(['order_number' => 'ORD' . str_pad(strtoupper(substr(md5(uniqid()), 0, 14)), 14, '0')]);

        $item = OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 20000,
            'subtotal' => 20000,
            'product_name' => $product->name,
            'status' => 'delivered',
        ]);

        return [$seller, $product, $order, $item];
    }

    public function test_admin_dashboard_orders_reviews_and_products_moderation_endpoints(): void
    {
        $admin = $this->makeUser('admin');
        $staffOrders = $this->makeUser('staff', ['orders.view']);
        $buyer = $this->makeUser('customer');
        $sellerUser = $this->makeUser('seller');

        [, $product, $order] = $this->makeOrderFixture($buyer, $sellerUser);

        Review::create([
            'product_id' => $product->id,
            'user_id' => $buyer->id,
            'value_for_money' => 4,
            'true_to_description' => 4,
            'product_quality' => 4,
            'shipping' => 4,
            'comment' => 'Suspicious review',
            'status' => 'active',
            'flagged_by' => $sellerUser->id,
            'flag_reason' => 'Spam',
        ]);

        // Dashboard metrics
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.total_orders', 1)
            ->assertJsonPath('data.flagged_reviews', 1);

        // Staff with orders.view can read orders, cannot moderate products
        $this->actingAs($staffOrders, 'sanctum')
            ->getJson('/api/admin/orders?search=' . $order->order_number)
            ->assertOk()
            ->assertJsonPath('data.orders.0.order_number', $order->order_number);

        $this->actingAs($staffOrders, 'sanctum')
            ->getJson("/api/admin/orders/{$order->order_number}")
            ->assertOk()
            ->assertJsonPath('data.order.order_number', $order->order_number);

        $this->actingAs($staffOrders, 'sanctum')
            ->getJson('/api/admin/products')
            ->assertStatus(403);

        // Flagged reviews queue
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/reviews?flagged_only=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.reviews');

        // Platform product listing & moderation
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/products?search=Escrow')
            ->assertOk()
            ->assertJsonCount(1, 'data.products');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/products/{$product->id}/moderate", [
                'status' => 'denied',
                'denial_reason' => 'Missing dimensions',
                'is_featured' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.product.status', 'denied')
            ->assertJsonPath('data.product.denial_reason', 'Missing dimensions');
    }

    public function test_dispute_holds_escrow_until_resolved_and_command_auto_releases_mature_earnings(): void
    {
        $admin = $this->makeUser('admin');
        $buyer = $this->makeUser('customer');
        $sellerUser = $this->makeUser('seller');

        [, , $order, $item] = $this->makeOrderFixture($buyer, $sellerUser);

        $payoutService = app(PayoutService::class);
        $earning = $payoutService->recordOrderItemEarning($item);
        $this->assertSame('pending', $earning->status);

        // Backdate available_at to simulate elapsed 48h hold
        $earning->update(['available_at' => now()->subHour()]);

        // Buyer opens dispute -> blocks escrow auto-release & confirm-delivery
        $disputeRes = $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/orders/{$order->order_number}/dispute", [
                'reason' => 'Item arrived damaged',
            ])
            ->assertStatus(201);

        $disputeId = $disputeRes->json('data.id');

        $this->artisan('payouts:release-escrow')->assertExitCode(0);
        $this->assertSame('pending', $earning->fresh()->status);

        $this->actingAs($buyer, 'sanctum')
            ->postJson("/api/orders/{$order->order_number}/confirm-delivery")
            ->assertStatus(422);

        // Admin resolves dispute in seller's favor -> releases escrow immediately
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/disputes/{$disputeId}/resolve", [
                'resolution' => 'resolved_release',
                'resolution_note' => 'Verified delivery photos',
            ])
            ->assertOk()
            ->assertJsonPath('data.earnings_released', 1);

        $this->assertSame('available', $earning->fresh()->status);
        $this->assertNotNull($earning->fresh()->released_at);

        // Second mature earning with no dispute auto-releases via scheduled command
        $buyer2 = $this->makeUser('customer');
        [, , , $item2] = $this->makeOrderFixture($buyer2, $sellerUser);
        $earning2 = $payoutService->recordOrderItemEarning($item2);
        $earning2->update(['available_at' => now()->subMinute()]);

        $this->artisan('payouts:release-escrow')->assertExitCode(0);
        $this->assertSame('available', $earning2->fresh()->status);
    }

    public function test_auto_payout_initiates_paystack_transfer_when_enabled(): void
    {
        config(['checkout.auto_payouts' => true]);

        Http::fake([
            'https://api.paystack.co/transferrecipient' => Http::response([
                'status' => true,
                'data' => ['recipient_code' => 'RCP_test123'],
            ], 200),
            'https://api.paystack.co/transfer' => Http::response([
                'status' => true,
                'data' => ['transfer_code' => 'TRF_test456', 'status' => 'otp'],
            ], 200),
        ]);

        $buyer = $this->makeUser('customer');
        $sellerUser = $this->makeUser('seller');
        [$seller, , , $item] = $this->makeOrderFixture($buyer, $sellerUser);

        $earning = app(PayoutService::class)->recordOrderItemEarning($item);
        $earning->update(['status' => 'available', 'released_at' => now()]);

        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/payouts', ['amount' => 10000])
            ->assertStatus(201)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.paystack_recipient_code', 'RCP_test123')
            ->assertJsonPath('data.paystack_transfer_code', 'TRF_test456');
    }
}
