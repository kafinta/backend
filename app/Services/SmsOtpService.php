<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

class SmsOtpService
{
    public function normalizePhone(string $phoneNumber): string
    {
        return (string) preg_replace('/[\s\-()]+/', '', trim($phoneNumber));
    }

    /**
     * Generate, store (hashed), and dispatch a 6-digit phone verification OTP.
     *
     * @return array{phone_number: string, expires_at: string, driver: string}
     */
    public function sendOtp(User $user, string $phoneNumber): array
    {
        $normalizedPhone = $this->normalizePhone($phoneNumber);
        if ($normalizedPhone === '') {
            throw new InvalidArgumentException('A valid phone number is required.');
        }

        $ttlMinutes = max(1, (int) config('services.sms.otp_ttl_minutes', 10));
        $expiresAt = now()->addMinutes($ttlMinutes);
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $cacheKey = $this->cacheKey($user->id);

        Cache::put($cacheKey, [
            'phone_number' => $normalizedPhone,
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => $expiresAt->toIso8601String(),
        ], $expiresAt);

        try {
            $driver = $this->dispatchSms($user, $normalizedPhone, $code, $ttlMinutes);
        } catch (\Throwable $e) {
            Cache::forget($cacheKey);
            throw $e;
        }

        return [
            'phone_number' => $normalizedPhone,
            'expires_at' => $expiresAt->toIso8601String(),
            'driver' => $driver,
        ];
    }

    /**
     * Verify a submitted 6-digit OTP against the cached challenge for the user.
     */
    public function verifyOtp(User $user, string $phoneNumber, string $code): string
    {
        $normalizedPhone = $this->normalizePhone($phoneNumber);
        $cacheKey = $this->cacheKey($user->id);
        $record = Cache::get($cacheKey);

        if (!is_array($record) || empty($record['expires_at']) || Carbon::parse($record['expires_at'])->isPast()) {
            Cache::forget($cacheKey);
            throw new InvalidArgumentException('Verification code expired or not requested. Request a new code.');
        }

        if (($record['phone_number'] ?? '') !== $normalizedPhone) {
            throw new InvalidArgumentException('Phone number does not match the number the verification code was sent to.');
        }

        $maxAttempts = max(1, (int) config('services.sms.max_attempts', 5));
        $attempts = (int) ($record['attempts'] ?? 0);

        if ($attempts >= $maxAttempts) {
            Cache::forget($cacheKey);
            throw new InvalidArgumentException('Too many invalid attempts. Request a new verification code.');
        }

        if (!Hash::check(trim($code), (string) ($record['code_hash'] ?? ''))) {
            $attempts++;
            if ($attempts >= $maxAttempts) {
                Cache::forget($cacheKey);
                throw new InvalidArgumentException('Too many invalid attempts. Request a new verification code.');
            }

            $record['attempts'] = $attempts;
            Cache::put($cacheKey, $record, Carbon::parse($record['expires_at']));

            throw new InvalidArgumentException('Invalid verification code.');
        }

        Cache::forget($cacheKey);

        return $normalizedPhone;
    }

    protected function dispatchSms(User $user, string $normalizedPhone, string $code, int $ttlMinutes): string
    {
        $driver = strtolower((string) config('services.sms.driver', 'log'));

        if ($driver === 'log') {
            Log::info('SMS OTP dispatched (log driver)', [
                'user_id' => $user->id,
                'phone_number' => $normalizedPhone,
                'otp' => $code,
                'ttl_minutes' => $ttlMinutes,
            ]);

            return $driver;
        }

        if ($driver === 'termii') {
            $this->sendViaTermii($normalizedPhone, $code, $ttlMinutes);

            return $driver;
        }

        throw new RuntimeException("Unsupported SMS driver [{$driver}].");
    }

    protected function sendViaTermii(string $normalizedPhone, string $code, int $ttlMinutes): void
    {
        $apiKey = (string) config('services.sms.termii.api_key');
        if ($apiKey === '') {
            throw new RuntimeException('Termii SMS is not configured. Set TERMII_API_KEY in .env.');
        }

        $baseUrl = rtrim((string) config('services.sms.termii.base_url', 'https://api.ng.termii.com'), '/');
        $senderId = (string) config('services.sms.termii.sender_id', 'Kafinta');
        $channel = (string) config('services.sms.termii.channel', 'dnd');

        $response = Http::baseUrl($baseUrl)
            ->acceptJson()
            ->asJson()
            ->timeout(15)
            ->connectTimeout(8)
            ->post('/api/sms/send', [
                'api_key' => $apiKey,
                'to' => ltrim($normalizedPhone, '+'),
                'from' => $senderId,
                'sms' => "Your Kafinta verification code is {$code}. Valid for {$ttlMinutes} minutes.",
                'type' => 'plain',
                'channel' => $channel,
            ]);

        if (!$response->successful()) {
            $message = $response->json('message') ?: $response->body() ?: 'Unknown gateway error';
            throw new RuntimeException('Termii SMS delivery failed: ' . $message);
        }
    }

    protected function cacheKey(int $userId): string
    {
        return "phone_otp_{$userId}";
    }
}
