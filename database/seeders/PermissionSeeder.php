<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public const DEFINITIONS = [
        ['slug' => 'users.manage', 'name' => 'Manage Staff & Access', 'group' => 'users', 'description' => 'Invite, deactivate, and assign permissions to staff accounts'],
        ['slug' => 'catalogue.manage', 'name' => 'Manage Catalogue', 'group' => 'catalogue', 'description' => 'Create, update, and delete categories, subcategories, locations, and attributes'],
        ['slug' => 'products.moderate', 'name' => 'Moderate Products', 'group' => 'products', 'description' => 'Approve, deny, feature, or unlist platform products'],
        ['slug' => 'orders.view', 'name' => 'View Global Orders', 'group' => 'orders', 'description' => 'Inspect marketplace orders across buyers and sellers'],
        ['slug' => 'kyc.review', 'name' => 'Review Seller KYC', 'group' => 'sellers', 'description' => 'View private KYC documents and approve or reject submissions'],
        ['slug' => 'refunds.review', 'name' => 'Review Refunds', 'group' => 'finance', 'description' => 'Approve or reject buyer refund requests'],
        ['slug' => 'payouts.manage', 'name' => 'Manage Payouts', 'group' => 'finance', 'description' => 'Process, complete, hold, or fail seller payouts'],
        ['slug' => 'reviews.moderate', 'name' => 'Moderate Reviews', 'group' => 'reviews', 'description' => 'Restore, flag, or remove product reviews'],
        ['slug' => 'conflicts.resolve', 'name' => 'Resolve Conflicts', 'group' => 'support', 'description' => 'Mediate and resolve buyer/seller disputes'],
        ['slug' => 'audit.view', 'name' => 'View Audit Logs', 'group' => 'security', 'description' => 'Read privileged admin and staff audit history'],
    ];

    public function run(): void
    {
        $permissionIds = [];
        foreach (self::DEFINITIONS as $definition) {
            $permission = Permission::updateOrCreate(
                ['slug' => $definition['slug']],
                [
                    'name' => $definition['name'],
                    'group' => $definition['group'],
                    'description' => $definition['description'],
                ]
            );
            $permissionIds[] = $permission->id;
        }

        // superadmin and admin hold all permissions; staff starts empty and receives direct grants
        foreach (['superadmin', 'admin'] as $roleSlug) {
            $role = Role::where('slug', $roleSlug)->first();
            if ($role) {
                $role->permissions()->syncWithoutDetaching($permissionIds);
            }
        }
    }
}
