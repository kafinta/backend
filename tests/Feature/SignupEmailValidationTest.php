<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SignupEmailValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_rejects_an_invalid_email_address(): void
    {
        $this->postJson('/api/user/signup', [
            'username' => 'invalid-email-user',
            'email' => 'not-an-email',
            'password' => 'Password1!',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    }

    public function test_signup_logs_user_in_with_normal_session_without_remember_me(): void
    {
        Mail::fake();
        Role::firstOrCreate(['slug' => 'customer'], ['name' => 'Customer']);

        $response = $this->postJson('/api/user/signup', [
            'username' => 'fresh_user',
            'email' => 'fresh_user@example.com',
            'password' => 'Password1!',
        ])
            ->assertOk()
            ->assertJsonPath('data.email_verification_required', true);

        $user = User::where('email', 'fresh_user@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNull($user->remember_token);

        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringStartsNotWith('remember_web_', $cookie->getName());
        }
    }
}
