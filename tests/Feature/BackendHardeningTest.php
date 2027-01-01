<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Seller;
use App\Models\Subcategory;
use App\Models\User;
use App\Models\Variant;
use App\Services\EmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BackendHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
        Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        $this->seed(\Database\Seeders\PermissionSeeder::class);
    }

    private function makeUserWithRole(string $roleSlug, ?string $email = null): User
    {
        $user = User::create([
            'username' => 'user_' . uniqid(),
            'email' => $email ?? 'user_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
        ]);
        $role = Role::where('slug', $roleSlug)->firstOrFail();
        $user->roles()->attach($role->id);
        return $user;
    }

    private function makeProduct(User $sellerUser, string $status = 'active', bool $manageStock = true, int $stock = 5): Product
    {
        $category = Category::create(['name' => 'Cat ' . uniqid(), 'slug' => 'cat-' . uniqid()]);
        $subcategory = Subcategory::create([
            'name' => 'Sub ' . uniqid(),
            'slug' => 'sub-' . uniqid(),
            'category_id' => $category->id,
        ]);

        return Product::create([
            'name' => 'Sofa ' . uniqid(),
            'slug' => 'sofa-' . uniqid(),
            'description' => 'Desc',
            'price' => 10000,
            'subcategory_id' => $subcategory->id,
            'user_id' => $sellerUser->id,
            'status' => $status,
            'manage_stock' => $manageStock,
            'stock_quantity' => $stock,
        ]);
    }

    public function test_public_can_view_variants_of_active_product_but_not_draft(): void
    {
        $seller = $this->makeUserWithRole('seller');
        $activeProduct = $this->makeProduct($seller, 'active');
        $draftProduct = $this->makeProduct($seller, 'draft');

        $activeVariant = Variant::create([
            'product_id' => $activeProduct->id,
            'name' => 'Red',
            'price' => 12000,
            'manage_stock' => true,
            'stock_quantity' => 4,
        ]);
        $draftVariant = Variant::create([
            'product_id' => $draftProduct->id,
            'name' => 'Blue',
            'price' => 12000,
            'manage_stock' => true,
            'stock_quantity' => 4,
        ]);

        $this->getJson("/api/products/{$activeProduct->id}/variants")->assertOk();
        $this->getJson("/api/products/variants/{$activeVariant->id}")->assertOk();

        $this->getJson("/api/products/{$draftProduct->id}/variants")->assertStatus(403);
        $this->getJson("/api/products/variants/{$draftVariant->id}")->assertStatus(403);

        $this->actingAs($seller, 'sanctum')
            ->getJson("/api/products/{$draftProduct->id}/variants")
            ->assertOk();
    }

    public function test_cart_enforces_stock_and_status_on_add_and_update_and_emits_availability(): void
    {
        $seller = $this->makeUserWithRole('seller');
        $buyer = $this->makeUserWithRole('customer');
        $product = $this->makeProduct($seller, 'active', true, 3);
        $draft = $this->makeProduct($seller, 'draft', true, 10);

        $this->actingAs($buyer, 'sanctum')
            ->postJson('/api/cart/items', ['product_id' => $draft->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('data.available_stock', 0);

        $addRes = $this->actingAs($buyer, 'sanctum')
            ->postJson('/api/cart/items', ['product_id' => $product->id, 'quantity' => 2])
            ->assertOk()
            ->assertJsonPath('data.is_available', true)
            ->assertJsonPath('data.stock_status', 'low_stock')
            ->assertJsonPath('data.max_quantity', 3);

        $itemId = $addRes->json('data.id');

        $this->actingAs($buyer, 'sanctum')
            ->putJson("/api/cart/items/{$itemId}", ['quantity' => 5])
            ->assertStatus(422)
            ->assertJsonPath('data.available_stock', 3);

        $this->actingAs($buyer, 'sanctum')
            ->putJson("/api/cart/items/{$itemId}", ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('data.quantity', 3)
            ->assertJsonPath('data.is_available', true);
    }

    public function test_kyc_approve_and_reject_persist_and_surface_in_progress(): void
    {
        $admin = $this->makeUserWithRole('admin');
        $sellerUser = $this->makeUserWithRole('seller');
        $seller = Seller::create([
            'user_id' => $sellerUser->id,
            'business_name' => 'Kafinta Studio',
            'business_address' => '1 Lagos Way',
            'phone_number' => '+2348000000000',
            'kyc_status' => 'pending',
            'is_verified' => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/kyc/{$seller->id}/reject", ['reason' => 'Blurry ID'])
            ->assertOk()
            ->assertJsonPath('data.kyc_status', 'rejected')
            ->assertJsonPath('data.kyc_rejection_reason', 'Blurry ID');

        $seller->refresh();
        $this->assertSame('rejected', $seller->kyc_status);
        $this->assertSame('Blurry ID', $seller->kyc_rejection_reason);
        $this->assertTrue($seller->is_verified);

        $progress = $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/progress')
            ->assertOk()
            ->json('data.optional_steps');

        $kycStep = collect($progress)->firstWhere('id', 'kyc_verification');
        $this->assertSame('rejected', $kycStep['status']);
        $this->assertSame('Blurry ID', $kycStep['rejection_reason']);
        $this->assertFalse($kycStep['completed']);

        $seller->update(['kyc_status' => 'pending']);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/kyc/{$seller->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.kyc_status', 'approved');

        $seller->refresh();
        $this->assertSame('approved', $seller->kyc_status);
        $this->assertNotNull($seller->kyc_verified_at);
    }

    public function test_email_verification_and_password_reset_work_after_cache_flush(): void
    {
        $user = $this->makeUserWithRole('customer');
        $emailService = app(EmailService::class);

        $tokenData = $emailService->generateVerificationToken($user);
        Cache::flush();

        $res = $emailService->verifyToken($tokenData['token']);
        $this->assertTrue($res['success']);
        $this->assertNotNull($user->fresh()->email_verified_at);

        $resetData = $emailService->generatePasswordResetToken($user);
        Cache::flush();

        $resetRes = $emailService->resetPasswordWithToken($resetData['token'], 'NewPass123!');
        $this->assertTrue($resetRes['success']);
        $this->assertTrue(Hash::check('NewPass123!', $user->fresh()->password));
    }

    public function test_two_factor_login_challenge_authenticates_user(): void
    {
        Mail::fake();
        $user = $this->makeUserWithRole('customer', '2fa@example.com');
        $user->two_factor_enabled = true;
        $user->save();

        $loginRes = $this->postJson('/api/user/login', [
            'email' => '2fa@example.com',
            'password' => 'Password1!',
        ])->assertOk()
          ->assertJsonPath('data.requires_2fa', true);

        $challengeToken = $loginRes->json('data.challenge_token');
        $this->assertNotEmpty($challengeToken);

        $cached = Cache::get("2fa_code_{$user->id}");
        $this->assertNotEmpty($cached['code']);

        $this->postJson('/api/2fa/challenge', [
            'challenge_token' => $challengeToken,
            'code' => $cached['code'],
        ])->assertOk()
          ->assertJsonPath('data.user.email', '2fa@example.com');

        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_inventory_blocks_negative_stock_and_allows_admin(): void
    {
        $seller = $this->makeUserWithRole('seller');
        $admin = $this->makeUserWithRole('admin');
        $product = $this->makeProduct($seller, 'active', true, 2);

        $this->actingAs($seller, 'sanctum')
            ->postJson("/api/inventory/products/{$product->id}/adjust", ['quantity' => -5])
            ->assertStatus(422);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/inventory/products/{$product->id}/adjust", ['quantity' => 3])
            ->assertOk()
            ->assertJsonPath('data.new_stock_quantity', 5);
    }
}
