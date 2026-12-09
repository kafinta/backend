<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
