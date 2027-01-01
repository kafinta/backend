<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AdminAuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'actor_id',
        'action',
        'target_type',
        'target_id',
        'outcome',
        'metadata',
        'ip_address',
        'created_at',
    ];

    protected $casts = [
        'metadata' => 'array',
        'created_at' => 'datetime',
    ];

    protected static array $sensitiveKeys = [
        'password',
        'password_confirmation',
        'token',
        'token_hash',
        'otp',
        'code',
        'verification_code',
        'secret',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'recovery_codes',
        'id_number',
        'bank_account_number',
    ];

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public static function record(
        string $action,
        ?int $actorId = null,
        ?string $targetType = null,
        int|string|null $targetId = null,
        string $outcome = 'success',
        array $metadata = [],
        ?string $ipAddress = null
    ): self {
        return self::create([
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId !== null ? (string) $targetId : null,
            'outcome' => $outcome,
            'metadata' => self::sanitizeMetadata($metadata),
            'ip_address' => $ipAddress,
            'created_at' => now(),
        ]);
    }

    protected static function sanitizeMetadata(array $metadata): array
    {
        $sanitized = [];
        foreach ($metadata as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::$sensitiveKeys, true)) {
                continue;
            }
            $sanitized[$key] = is_array($value) ? self::sanitizeMetadata($value) : $value;
        }
        return $sanitized;
    }
}
