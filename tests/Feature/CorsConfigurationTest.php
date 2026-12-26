<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class CorsConfigurationTest extends TestCase
{
    /**
     * Load config/cors.php with temporary environment overrides and restore them cleanly.
     *
     * @param  array<string, string|null>  $envOverrides
     * @return array<string, mixed>
     */
    private function loadCorsConfigWithEnv(array $envOverrides): array
    {
        $previous = [];
        foreach ($envOverrides as $key => $value) {
            $previous[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv("{$key}={$value}");
            }
        }

        try {
            return require config_path('cors.php');
        } finally {
            foreach ($previous as $key => $original) {
                if ($original === null) {
                    unset($_ENV[$key], $_SERVER[$key]);
                    putenv($key);
                } else {
                    $_ENV[$key] = $original;
                    $_SERVER[$key] = $original;
                    putenv("{$key}={$original}");
                }
            }
        }
    }

    public function test_cors_normalizes_frontend_url_origin_and_excludes_localhost_in_production(): void
    {
        $cors = $this->loadCorsConfigWithEnv([
            'APP_ENV' => 'production',
            'APP_URL' => 'https://api.kafinta.test',
            'FRONTEND_URL' => 'https://frontend.example.com/',
            'ADMIN_URL' => null,
            'CORS_ALLOWED_ORIGINS' => null,
            'CORS_ALLOWED_ORIGIN_PATTERNS' => null,
        ]);

        $this->assertSame([
            'https://frontend.example.com',
            'https://api.kafinta.test',
        ], $cors['allowed_origins']);
        $this->assertSame([], $cors['allowed_origins_patterns']);
    }

    public function test_cors_supports_explicit_allowed_origins_and_patterns(): void
    {
        $cors = $this->loadCorsConfigWithEnv([
            'APP_ENV' => 'production',
            'CORS_ALLOWED_ORIGINS' => 'https://frontend.example.com/, https://admin.example.com',
            'CORS_ALLOWED_ORIGIN_PATTERNS' => '^https://preview-.*\\.example\\.com$',
        ]);

        $this->assertSame([
            'https://frontend.example.com',
            'https://admin.example.com',
        ], $cors['allowed_origins']);
        $this->assertSame([
            '^https://preview-.*\\.example\\.com$',
        ], $cors['allowed_origins_patterns']);
    }

    public function test_cors_middleware_allows_configured_origin_and_blocks_unknown_origin(): void
    {
        Config::set('cors.allowed_origins', ['https://frontend.example.com']);
        Config::set('cors.allowed_origins_patterns', []);

        $allowed = $this->withHeaders(['Origin' => 'https://frontend.example.com'])
            ->getJson('/api/categories');

        $allowed->assertHeader('Access-Control-Allow-Origin', 'https://frontend.example.com');
        $allowed->assertHeader('Access-Control-Allow-Credentials', 'true');

        $blockedSingle = $this->withHeaders(['Origin' => 'https://untrusted.example.net'])
            ->getJson('/api/categories');

        $this->assertNotSame(
            'https://untrusted.example.net',
            $blockedSingle->headers->get('Access-Control-Allow-Origin')
        );

        Config::set('cors.allowed_origins', [
            'https://frontend.example.com',
            'https://api.kafinta.test',
        ]);

        $blockedMulti = $this->withHeaders(['Origin' => 'https://untrusted.example.net'])
            ->getJson('/api/categories');

        $this->assertNull($blockedMulti->headers->get('Access-Control-Allow-Origin'));
    }
}
