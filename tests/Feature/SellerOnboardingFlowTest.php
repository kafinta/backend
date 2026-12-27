<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Role;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SellerOnboardingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);
        Role::firstOrCreate(['slug' => 'seller'], ['name' => 'Seller']);
        Role::firstOrCreate(['slug' => 'admin'], ['name' => 'Admin']);
        config(['services.paystack.secret_key' => 'sk_test_dummy']);
    }

    private function makeUser(string $roleSlug = 'customer', bool $emailVerified = true): User
    {
        $user = User::create([
            'username' => 'u_' . uniqid(),
            'email' => 'u_' . uniqid() . '@example.com',
            'password' => Hash::make('Password1!'),
            'email_verified_at' => $emailVerified ? now() : null,
        ]);
        $user->roles()->attach(Role::where('slug', $roleSlug)->firstOrFail()->id);
        return $user;
    }

    public function test_consolidated_onboard_saves_profile_and_agreement_and_keeps_is_verified_false_until_kyc(): void
    {
        $user = $this->makeUser('customer', false);
        $category = Category::create(['name' => 'Furniture', 'slug' => 'furniture']);

        // Validation returns structured errors bag
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/onboard', [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['business_name', 'business_address', 'agreement_accepted']]);

        // Unverified email/phone saves profile + agreement without activating seller role yet
        $partial = $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/onboard', [
                'business_name' => 'Kafinta Craft',
                'business_description' => 'Handcrafted tables',
                'business_address' => '12 Admiralty Way',
                'city' => 'Lekki',
                'state' => 'Lagos',
                'business_category_id' => $category->id,
                'years_in_business' => 4,
                'phone_number' => '+2348012345678',
                'agreement_accepted' => true,
                'agreement_version' => '1.0',
            ])
            ->assertOk()
            ->assertJsonPath('data.onboarding_completed', false)
            ->assertJsonPath('data.is_seller', false)
            ->assertJsonPath('data.is_verified', false)
            ->assertJsonPath('data.seller.city', 'Lekki')
            ->assertJsonPath('data.seller.state', 'Lagos')
            ->assertJsonPath('data.seller.years_in_business', 4);

        $this->assertContains('Email verification', $partial->json('data.missing_required_steps'));
        $this->assertContains('Phone verification', $partial->json('data.missing_required_steps'));

        // Verify email & phone, then complete onboarding
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => '+2348012345678',
                'verification_code' => '123456',
            ])
            ->assertOk();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/complete-onboarding')
            ->assertOk()
            ->assertJsonPath('data.is_seller', true)
            ->assertJsonPath('data.is_verified', false);

        $seller = Seller::where('user_id', $user->id)->firstOrFail();
        $this->assertFalse($seller->is_verified);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/seller/progress')
            ->assertOk()
            ->assertJsonPath('data.onboarding_completed', true)
            ->assertJsonPath('data.is_verified', false)
            ->assertJsonPath('data.payout_eligible', false);
    }

    public function test_bank_lookup_account_resolution_and_kyc_payout_gating(): void
    {
        Http::fake([
            'https://api.paystack.co/bank/resolve*' => Http::response([
                'status' => true,
                'message' => 'Account number resolved',
                'data' => [
                    'account_number' => '0123456789',
                    'account_name' => 'KAFINTA CRAFT LTD',
                    'bank_id' => 9,
                ],
            ], 200),
            'https://api.paystack.co/bank?*' => Http::response([
                'status' => true,
                'message' => 'Banks retrieved',
                'data' => [
                    ['name' => 'Guaranty Trust Bank', 'code' => '058', 'slug' => 'gtbank', 'type' => 'nuban', 'active' => true],
                ],
            ], 200),
        ]);

        $sellerUser = $this->makeUser('seller', true);
        $admin = $this->makeUser('admin', true);

        $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/banks')
            ->assertOk()
            ->assertJsonPath('data.banks.0.code', '058');

        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/resolve-bank', [
                'account_number' => '0123456789',
                'bank_code' => '058',
            ])
            ->assertOk()
            ->assertJsonPath('data.account_name', 'KAFINTA CRAFT LTD');

        // PayPal is rejected
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-payment-info', [
                'payment_method' => 'paypal',
                'paypal_email' => 'seller@example.com',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['payment_method']]);

        // Omitting bank_account_name resolves it from Paystack automatically
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-payment-info', [
                'bank_name' => 'Guaranty Trust Bank',
                'bank_code' => '058',
                'bank_account_number' => '0123456789',
            ])
            ->assertOk()
            ->assertJsonPath('data.seller.bank_account_name', 'KAFINTA CRAFT LTD')
            ->assertJsonPath('data.seller.payment_method', 'bank_transfer');

        $seller = Seller::where('user_id', $sellerUser->id)->firstOrFail();

        // Payout blocked until KYC is approved
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/payouts', ['amount' => 1000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Complete and verify your KYC before requesting a payout.');

        // Admin approves KYC -> payout_eligible becomes true
        $seller->update(['kyc_status' => 'pending']);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/kyc/{$seller->id}/approve")
            ->assertOk();

        $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/progress')
            ->assertOk()
            ->assertJsonPath('data.is_verified', true)
            ->assertJsonPath('data.payout_eligible', true);
    }
}
