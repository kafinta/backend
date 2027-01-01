<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Role;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
        $this->seed(\Database\Seeders\PermissionSeeder::class);
        config([
            'services.paystack.secret_key' => 'sk_test_dummy',
            'services.sms.driver' => 'log',
            'services.sms.max_attempts' => 5,
        ]);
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

    private function issueLoggedOtp(User $user, string $phone): string
    {
        $capturedOtp = null;
        Log::listen(function (MessageLogged $event) use (&$capturedOtp) {
            if ($event->message === 'SMS OTP dispatched (log driver)' && !empty($event->context['otp'])) {
                $capturedOtp = (string) $event->context['otp'];
            }
        });

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/send-phone-otp', ['phone_number' => $phone])
            ->assertOk()
            ->assertJsonPath('data.driver', 'log');

        $this->assertNotNull($capturedOtp);
        return $capturedOtp;
    }

    public function test_consolidated_onboard_completes_without_phone_otp_and_keeps_is_verified_false_until_kyc(): void
    {
        $user = $this->makeUser('customer', false);
        $category = Category::create(['name' => 'Furniture', 'slug' => 'furniture']);

        // Validation returns structured errors bag
        $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/onboard', [])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['business_name', 'business_address', 'agreement_accepted']]);

        // Unverified email saves profile + agreement without activating seller role yet; phone is optional at onboarding
        $partial = $this->actingAs($user, 'sanctum')
            ->postJson('/api/seller/onboard', [
                'business_name' => 'Kafinta Craft',
                'business_description' => 'Handcrafted tables',
                'business_address' => '12 Admiralty Way',
                'city' => 'Lekki',
                'state' => 'Lagos',
                'business_category_id' => $category->id,
                'years_in_business' => 4,
                'phone_number' => '+234 801 234 5678',
                'agreement_accepted' => true,
                'agreement_version' => '1.0',
            ])
            ->assertOk()
            ->assertJsonPath('data.onboarding_completed', false)
            ->assertJsonPath('data.is_seller', false)
            ->assertJsonPath('data.is_verified', false)
            ->assertJsonPath('data.seller.city', 'Lekki')
            ->assertJsonPath('data.seller.state', 'Lagos')
            ->assertJsonPath('data.seller.years_in_business', 4)
            ->assertJsonPath('data.seller.phone_number', '+2348012345678');

        $this->assertSame(['Email verification'], $partial->json('data.missing_required_steps'));

        // Verify email only -> seller can complete onboarding without phone OTP (Option C)
        $user->forceFill(['email_verified_at' => now()])->save();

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
            ->assertJsonPath('data.phone_verified', false)
            ->assertJsonPath('data.kyc_approved', false)
            ->assertJsonPath('data.payout_eligible', false);
    }

    public function test_bank_lookup_phone_otp_and_kyc_gate_payment_setup_and_payouts(): void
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

        // Bank update blocked before phone OTP verification
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-payment-info', [
                'bank_name' => 'Guaranty Trust Bank',
                'bank_code' => '058',
                'bank_account_number' => '0123456789',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Verify your phone number via SMS OTP before saving bank payout details.');

        // Issue and verify real OTP via log driver
        $otp = $this->issueLoggedOtp($sellerUser, '+2348012345678');

        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => '+2348012345678',
                'verification_code' => $otp,
            ])
            ->assertOk();

        // After phone verification, Paystack resolves bank_account_name when omitted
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

        // Payout blocked until KYC is also approved
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/payouts', ['amount' => 1000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Complete and verify your KYC before requesting a payout.');

        // Admin approves KYC -> phone_verified, kyc_approved, and payout_eligible are all true
        $seller->update(['kyc_status' => 'pending']);
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/admin/kyc/{$seller->id}/approve")
            ->assertOk();

        $this->actingAs($sellerUser, 'sanctum')
            ->getJson('/api/seller/progress')
            ->assertOk()
            ->assertJsonPath('data.is_verified', true)
            ->assertJsonPath('data.phone_verified', true)
            ->assertJsonPath('data.kyc_approved', true)
            ->assertJsonPath('data.payout_eligible', true);
    }

    public function test_sms_otp_enforces_attempt_limits_resets_on_phone_change_and_supports_termii(): void
    {
        $sellerUser = $this->makeUser('seller', true);
        $category = Category::create(['name' => 'Lighting', 'slug' => 'lighting']);
        config(['services.sms.max_attempts' => 2]);

        $otp = $this->issueLoggedOtp($sellerUser, '+2348099999999');

        // Wrong code first attempt
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => '+2348099999999',
                'verification_code' => '000000',
            ])
            ->assertStatus(422);

        // Second wrong attempt invalidates the challenge
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => '+2348099999999',
                'verification_code' => '111111',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Too many invalid attempts. Request a new verification code.');

        // Previously issued code no longer works once invalidated
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => '+2348099999999',
                'verification_code' => $otp,
            ])
            ->assertStatus(422);

        // Termii driver dispatch via Http::fake
        config([
            'services.sms.driver' => 'termii',
            'services.sms.termii.api_key' => 'termii_test_key',
            'services.sms.termii.sender_id' => 'Kafinta',
            'services.sms.termii.channel' => 'dnd',
        ]);

        Http::fake([
            'https://api.ng.termii.com/api/sms/send' => Http::response(['message' => 'Successfully Sent'], 200),
        ]);

        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/send-phone-otp', ['phone_number' => '+2348099999999'])
            ->assertOk()
            ->assertJsonPath('data.driver', 'termii');

        Http::assertSent(fn ($request) =>
            $request->url() === 'https://api.ng.termii.com/api/sms/send'
            && $request['api_key'] === 'termii_test_key'
            && $request['to'] === '2348099999999'
            && $request['channel'] === 'dnd'
        );

        // Verify phone directly via log driver + update-profile changing phone clears phone_verified_at
        config(['services.sms.driver' => 'log']);
        $freshOtp = $this->issueLoggedOtp($sellerUser, '+2348099999999');
        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/verify-phone', [
                'phone_number' => '+2348099999999',
                'verification_code' => $freshOtp,
            ])
            ->assertOk();

        $seller = Seller::where('user_id', $sellerUser->id)->firstOrFail();
        $this->assertNotNull($seller->phone_verified_at);

        $this->actingAs($sellerUser, 'sanctum')
            ->postJson('/api/seller/update-profile', [
                'business_name' => 'Lamps Co',
                'business_address' => '5 Marina',
                'business_category_id' => $category->id,
                'phone_number' => '+2348011112222',
            ])
            ->assertOk();

        $this->assertNull($seller->fresh()->phone_verified_at);
    }
}
