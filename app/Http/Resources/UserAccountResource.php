<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserAccountResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'email' => $this->email,
            'phone_number' => $this->phone_number,
            'profile_picture' => $this->profile_picture,
            'email_verified_at' => $this->email_verified_at,
            'is_active' => $this->isActive(),
            'two_factor_enabled' => (bool) $this->two_factor_enabled,
            'roles' => $this->roles->pluck('slug'),
            'permissions' => $this->allPermissionSlugs(),
        ];
    }
}