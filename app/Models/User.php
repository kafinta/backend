<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'username',
        'email',
        'password',
        'phone_number',
        'profile_picture',
        'provider',
        'provider_id',
        'provider_token',
        'provider_refresh_token',
        'provider_token_expires_at',
        'two_factor_enabled',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'provider_token_expires_at' => 'datetime',
        'two_factor_enabled' => 'boolean',
        'is_active' => 'boolean',
        'deactivated_at' => 'datetime',
    ];

    // Profile functionality has been merged into the User model

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function directPermissions()
    {
        return $this->belongsToMany(Permission::class, 'permission_user')
            ->withPivot('granted_by')
            ->withTimestamps();
    }

    public function hasRole($role)
    {
        return $this->roles()->where('slug', $role)->exists();
    }

    /**
     * Check if the user is a platform superadmin.
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasRole('superadmin');
    }

    /**
     * Check if the user is a seller
     *
     * @return bool
     */
    public function isSeller()
    {
        return $this->hasRole('seller');
    }

    /**
     * Check if the user is a business admin or superadmin.
     *
     * @return bool
     */
    public function isAdmin()
    {
        return $this->roles()->whereIn('slug', ['admin', 'superadmin'])->exists();
    }

    /**
     * Check if the user is a staff account.
     */
    public function isStaff(): bool
    {
        return $this->hasRole('staff');
    }

    /**
     * Check if the user holds any privileged role (superadmin, admin, staff).
     */
    public function isPrivileged(): bool
    {
        return $this->roles()->whereIn('slug', ['superadmin', 'admin', 'staff'])->exists();
    }

    /**
     * Check whether the account is currently active.
     */
    public function isActive(): bool
    {
        return $this->is_active !== false;
    }

    /**
     * Return unique sorted permission slugs inherited from roles and assigned directly.
     *
     * @return array<int, string>
     */
    public function allPermissionSlugs(): array
    {
        if ($this->isSuperAdmin()) {
            return Permission::query()->orderBy('slug')->pluck('slug')->all();
        }

        $rolePermissions = Permission::query()
            ->whereHas('roles.users', fn ($q) => $q->where('users.id', $this->id))
            ->pluck('slug')
            ->all();

        $directPermissions = $this->directPermissions()->pluck('slug')->all();

        $all = array_values(array_unique(array_merge($rolePermissions, $directPermissions)));
        sort($all);

        return $all;
    }

    /**
     * Check if the user possesses a given permission slug.
     */
    public function hasPermission(string $permission): bool
    {
        if (!$this->isActive()) {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($permission, $this->allPermissionSlugs(), true);
    }

    /**
     * Revoke all active Sanctum tokens, database sessions, and remember tokens.
     */
    public function revokeAllSessions(): void
    {
        if (Schema::hasTable('personal_access_tokens')) {
            DB::table('personal_access_tokens')
                ->where('tokenable_type', self::class)
                ->where('tokenable_id', $this->id)
                ->delete();
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $this->id)->delete();
        }

        $this->setRememberToken(Str::random(60));
        $this->save();
    }

    /**
     * Get the seller profile associated with the user
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function seller()
    {
        return $this->hasOne(Seller::class);
    }

    /**
     * Get the products that belong to the user
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function products()
    {
        return $this->hasMany(Product::class);
    }

    /**
     * Check if the user is an OAuth user
     *
     * @return bool
     */
    public function isOAuthUser()
    {
        return !is_null($this->provider);
    }

    /**
     * Check if the user has a password set
     *
     * @return bool
     */
    public function hasPassword()
    {
        return !is_null($this->password);
    }

    /**
     * Check if the OAuth token is expired
     *
     * @return bool
     */
    public function isOAuthTokenExpired()
    {
        if (!$this->provider_token_expires_at) {
            return false;
        }

        return $this->provider_token_expires_at->isPast();
    }

    /**
     * Get the user's OAuth provider display name
     *
     * @return string|null
     */
    public function getProviderDisplayName()
    {
        return match($this->provider) {
            'google' => 'Google',
            'facebook' => 'Facebook',
            'apple' => 'Apple',
            default => $this->provider ? ucfirst($this->provider) : null,
        };
    }
}
