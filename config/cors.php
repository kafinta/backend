<?php

$normalizeOrigin = static function (?string $url): ?string {
    $trimmed = trim((string) $url);
    if ($trimmed === '') {
        return null;
    }

    if ($trimmed === '*') {
        return '*';
    }

    $parts = parse_url($trimmed);
    if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return rtrim($trimmed, '/');
    }

    return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
};

$explicitOrigins = env('CORS_ALLOWED_ORIGINS');

$allowedOrigins = is_string($explicitOrigins) && trim($explicitOrigins) !== ''
    ? array_map($normalizeOrigin, explode(',', $explicitOrigins))
    : array_merge(
        [
            $normalizeOrigin(env('FRONTEND_URL', 'http://localhost:3000')),
            $normalizeOrigin(env('ADMIN_URL')),
            $normalizeOrigin(env('APP_URL')),
        ],
        env('APP_ENV', 'production') === 'production'
            ? []
            : ['http://localhost:3000', 'http://127.0.0.1:3000']
    );

$originPatternsEnv = env('CORS_ALLOWED_ORIGIN_PATTERNS');
$allowedOriginPatterns = is_string($originPatternsEnv) && trim($originPatternsEnv) !== ''
    ? array_values(array_filter(array_map('trim', explode(',', $originPatternsEnv))))
    : [];

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_values(array_unique(array_filter($allowedOrigins))),

    'allowed_origins_patterns' => $allowedOriginPatterns,

    'allowed_headers' => ['*'],

    'exposed_headers' => ['*'],

    'max_age' => 0,

    'supports_credentials' => true,

];
