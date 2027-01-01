<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserAccountResource;
use App\Models\AdminAuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffInvitation;
use App\Models\User;
use App\Services\EmailService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AdminStaffController extends ImprovedController
{
    public function __construct(private EmailService $emailService)
    {
    }

    /**
     * List available permissions the caller is allowed to assign.
     * GET /api/admin/permissions
     */
    public function listPermissions()
    {
        $caller = auth()->user();
        $allowedSlugs = $caller->allPermissionSlugs();

        $permissions = Permission::query()
            ->when(!$caller->isSuperAdmin(), fn ($q) => $q->whereIn('slug', $allowedSlugs))
            ->orderBy('group')
            ->orderBy('slug')
            ->get(['id', 'slug', 'name', 'group', 'description']);

        return $this->respondWithSuccess('Permissions retrieved successfully', 200, [
            'permissions' => $permissions,
        ]);
    }

    /**
     * List privileged accounts (superadmin, admin, staff) and pending invitations.
     * GET /api/admin/staff
     */
    public function index(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));

        $staff = User::query()
            ->whereHas('roles', fn ($q) => $q->whereIn('slug', ['superadmin', 'admin', 'staff']))
            ->with(['roles:id,slug,name', 'directPermissions:id,slug,name,group'])
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        $members = collect($staff->items())->map(function (User $user) {
            return [
                'id' => $user->id,
                'username' => $user->username,
                'email' => $user->email,
                'is_active' => $user->isActive(),
                'deactivated_at' => $user->deactivated_at,
                'two_factor_enabled' => (bool) $user->two_factor_enabled,
                'roles' => $user->roles->pluck('slug')->values()->all(),
                'direct_permissions' => $user->directPermissions->pluck('slug')->values()->all(),
                'permissions' => $user->allPermissionSlugs(),
                'created_at' => $user->created_at,
            ];
        })->values()->all();

        $pendingInvitations = StaffInvitation::query()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->with('inviter:id,username,email')
            ->orderBy('created_at', 'desc')
            ->get();

        return $this->respondWithSuccess('Staff accounts retrieved successfully', 200, [
            'staff' => $members,
            'pending_invitations' => $pendingInvitations,
            'pagination' => [
                'current_page' => $staff->currentPage(),
                'last_page' => $staff->lastPage(),
                'per_page' => $staff->perPage(),
                'total' => $staff->total(),
                'has_more_pages' => $staff->hasMorePages(),
            ],
        ]);
    }

    /**
     * Invite a named staff member with explicit permission grants.
     * POST /api/admin/staff/invitations
     */
    public function invite(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'permissions' => 'required|array|min:1',
            'permissions.*' => 'string|exists:permissions,slug',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        $email = Str::lower(trim($request->input('email')));
        if (User::whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return $this->respondWithValidationError([
                'email' => ['An account with this email already exists.'],
            ], 422);
        }

        $caller = auth()->user();
        $requestedPermissions = array_values(array_unique($request->input('permissions')));
        $callerPermissions = $caller->allPermissionSlugs();

        if (!$caller->isSuperAdmin()) {
            $unauthorized = array_values(array_diff($requestedPermissions, $callerPermissions));
            if (!empty($unauthorized)) {
                AdminAuditLog::record(
                    action: 'staff.invite',
                    actorId: $caller->id,
                    targetType: StaffInvitation::class,
                    targetId: $email,
                    outcome: 'denied',
                    metadata: ['unauthorized_permissions' => $unauthorized],
                    ipAddress: $request->ip()
                );

                return $this->respondWithError(
                    'You cannot grant permissions you do not hold: ' . implode(', ', $unauthorized),
                    403
                );
            }
        }

        // Revoke any previous pending invitation for the same email
        StaffInvitation::whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        $plainToken = Str::random(64);
        $invitation = StaffInvitation::create([
            'email' => $email,
            'name' => trim($request->input('name')),
            'token_hash' => hash('sha256', $plainToken),
            'permissions' => $requestedPermissions,
            'invited_by' => $caller->id,
            'expires_at' => now()->addDays(7),
        ]);

        AdminAuditLog::record(
            action: 'staff.invited',
            actorId: $caller->id,
            targetType: StaffInvitation::class,
            targetId: $invitation->id,
            outcome: 'success',
            metadata: ['email' => $email, 'permissions' => $requestedPermissions],
            ipAddress: $request->ip()
        );

        $inviteBaseUrl = rtrim((string) env('ADMIN_URL', config('app.frontend_url')), '/');
        $inviteUrl = $inviteBaseUrl . '/accept-invite?token=' . urlencode($plainToken);

        $emailSent = $this->emailService->sendNotification(
            new User(['email' => $email, 'username' => $invitation->name]),
            'You have been invited to Kafinta Admin',
            'notification',
            [
                'message' => "You have been invited to join Kafinta as staff. Accept your invitation here: {$inviteUrl}",
                'type' => 'staff_invitation',
            ]
        );

        return $this->respondWithSuccess('Staff invitation created successfully', 201, [
            'invitation' => $invitation,
            'invitation_sent' => (bool) $emailSent,
            'invite_url' => app()->environment('local', 'testing') ? $inviteUrl : null,
        ]);
    }

    /**
     * Revoke a pending staff invitation.
     * DELETE /api/admin/staff/invitations/{invitation}
     */
    public function revokeInvitation(Request $request, StaffInvitation $invitation)
    {
        if ($invitation->accepted_at !== null) {
            return $this->respondWithError('Cannot revoke an already accepted invitation.', 422);
        }

        $invitation->update(['revoked_at' => now()]);

        AdminAuditLog::record(
            action: 'staff.invitation_revoked',
            actorId: auth()->id(),
            targetType: StaffInvitation::class,
            targetId: $invitation->id,
            outcome: 'success',
            metadata: ['email' => $invitation->email],
            ipAddress: $request->ip()
        );

        return $this->respondWithSuccess('Invitation revoked successfully', 200);
    }

    /**
     * Accept a staff invitation and create the invited account with mandatory 2FA.
     * POST /api/auth/invitations/accept
     */
    public function acceptInvitation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string',
            'username' => 'nullable|string|min:3|max:50|alpha_dash|unique:users,username',
            'password' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        $tokenHash = hash('sha256', $request->input('token'));
        $invitation = StaffInvitation::where('token_hash', $tokenHash)->first();

        if (!$invitation || !$invitation->isPending()) {
            return $this->respondWithError('Invalid, revoked, or expired invitation token.', 422);
        }

        if (User::whereRaw('LOWER(email) = ?', [Str::lower($invitation->email)])->exists()) {
            return $this->respondWithError('An account with this email already exists.', 422);
        }

        $recoveryCodes = [];
        for ($i = 0; $i < 8; $i++) {
            $recoveryCodes[] = strtoupper(Str::random(10));
        }

        $user = DB::transaction(function () use ($request, $invitation, $recoveryCodes) {
            $username = $request->input('username');
            if (!$username) {
                $base = Str::slug($invitation->name, '_') ?: Str::before($invitation->email, '@');
                $username = $base;
                $suffix = 1;
                while (User::where('username', $username)->exists()) {
                    $username = $base . '_' . $suffix++;
                }
            }

            $user = User::create([
                'username' => $username,
                'email' => $invitation->email,
                'password' => Hash::make($request->input('password')),
                'two_factor_enabled' => true,
                'two_factor_recovery_codes' => json_encode($recoveryCodes),
            ]);

            $user->forceFill([
                'email_verified_at' => now(),
                'is_active' => true,
            ])->save();

            $staffRole = Role::firstOrCreate(['slug' => 'staff'], ['name' => 'Staff']);
            $user->roles()->syncWithoutDetaching([$staffRole->id]);

            $permissionIds = Permission::whereIn('slug', $invitation->permissions ?? [])->pluck('id')->all();
            if (!empty($permissionIds)) {
                $pivotData = [];
                foreach ($permissionIds as $permissionId) {
                    $pivotData[$permissionId] = ['granted_by' => $invitation->invited_by];
                }
                $user->directPermissions()->sync($pivotData);
            }

            $invitation->update(['accepted_at' => now()]);

            AdminAuditLog::record(
                action: 'staff.invitation_accepted',
                actorId: $user->id,
                targetType: User::class,
                targetId: $user->id,
                outcome: 'success',
                metadata: [
                    'invitation_id' => $invitation->id,
                    'permissions' => $invitation->permissions ?? [],
                ],
                ipAddress: $request->ip()
            );

            return $user;
        });

        return $this->respondWithSuccess(
            'Invitation accepted. Two-factor authentication is enabled; save your recovery codes and sign in.',
            201,
            [
                'user' => new UserAccountResource($user),
                'recovery_codes' => $recoveryCodes,
            ]
        );
    }

    /**
     * Update direct permissions assigned to a staff member.
     * PATCH /api/admin/staff/{user}/access
     */
    public function updateAccess(Request $request, User $user)
    {
        $caller = auth()->user();

        if ($user->isSuperAdmin()) {
            return $this->respondWithError('Superadmin access cannot be modified here.', 403);
        }

        if ($user->hasRole('admin') && !$caller->isSuperAdmin()) {
            return $this->respondWithError('Only a superadmin can modify a business admin account.', 403);
        }

        $validator = Validator::make($request->all(), [
            'permissions' => 'present|array',
            'permissions.*' => 'string|exists:permissions,slug',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        if (!$user->isStaff() && !$user->hasRole('admin')) {
            return $this->respondWithError('Target user is not a staff or admin account.', 422);
        }

        $requestedPermissions = array_values(array_unique($request->input('permissions')));
        if (!$caller->isSuperAdmin()) {
            $unauthorized = array_values(array_diff($requestedPermissions, $caller->allPermissionSlugs()));
            if (!empty($unauthorized)) {
                AdminAuditLog::record(
                    action: 'staff.access_update',
                    actorId: $caller->id,
                    targetType: User::class,
                    targetId: $user->id,
                    outcome: 'denied',
                    metadata: ['unauthorized_permissions' => $unauthorized],
                    ipAddress: $request->ip()
                );

                return $this->respondWithError(
                    'You cannot grant permissions you do not hold: ' . implode(', ', $unauthorized),
                    403
                );
            }
        }

        $permissionIds = Permission::whereIn('slug', $requestedPermissions)->pluck('id')->all();
        $pivotData = [];
        foreach ($permissionIds as $permissionId) {
            $pivotData[$permissionId] = ['granted_by' => $caller->id];
        }

        $user->directPermissions()->sync($pivotData);

        AdminAuditLog::record(
            action: 'staff.access_updated',
            actorId: $caller->id,
            targetType: User::class,
            targetId: $user->id,
            outcome: 'success',
            metadata: ['permissions' => $requestedPermissions],
            ipAddress: $request->ip()
        );

        return $this->respondWithSuccess('Staff permissions updated successfully', 200, [
            'user' => new UserAccountResource($user->fresh()),
        ]);
    }

    /**
     * Deactivate a privileged account and immediately revoke all active sessions/tokens.
     * POST /api/admin/staff/{user}/deactivate
     */
    public function deactivate(Request $request, User $user)
    {
        $caller = auth()->user();

        if ($user->id === $caller->id) {
            return $this->respondWithError('You cannot deactivate your own account.', 422);
        }

        if ($user->isSuperAdmin()) {
            if (!$caller->isSuperAdmin()) {
                return $this->respondWithError('Only a superadmin can deactivate a superadmin.', 403);
            }

            $activeSuperAdmins = User::whereHas('roles', fn ($q) => $q->where('slug', 'superadmin'))
                ->where('is_active', true)
                ->count();
            if ($activeSuperAdmins <= 1) {
                return $this->respondWithError('Cannot deactivate the last active superadmin.', 422);
            }
        }

        if ($user->hasRole('admin') && !$caller->isSuperAdmin()) {
            return $this->respondWithError('Only a superadmin can deactivate a business admin.', 403);
        }

        $user->forceFill([
            'is_active' => false,
            'deactivated_at' => now(),
            'deactivated_by' => $caller->id,
        ])->save();

        $user->revokeAllSessions();

        AdminAuditLog::record(
            action: 'staff.deactivated',
            actorId: $caller->id,
            targetType: User::class,
            targetId: $user->id,
            outcome: 'success',
            metadata: ['email' => $user->email],
            ipAddress: $request->ip()
        );

        return $this->respondWithSuccess('Account deactivated and active sessions revoked.', 200, [
            'user' => new UserAccountResource($user->fresh()),
        ]);
    }

    /**
     * Reactivate a previously deactivated privileged account.
     * POST /api/admin/staff/{user}/reactivate
     */
    public function reactivate(Request $request, User $user)
    {
        $caller = auth()->user();

        if (($user->isSuperAdmin() || $user->hasRole('admin')) && !$caller->isSuperAdmin()) {
            return $this->respondWithError('Only a superadmin can reactivate an admin or superadmin.', 403);
        }

        $user->forceFill([
            'is_active' => true,
            'deactivated_at' => null,
            'deactivated_by' => null,
        ])->save();

        AdminAuditLog::record(
            action: 'staff.reactivated',
            actorId: $caller->id,
            targetType: User::class,
            targetId: $user->id,
            outcome: 'success',
            metadata: ['email' => $user->email],
            ipAddress: $request->ip()
        );

        return $this->respondWithSuccess('Account reactivated successfully.', 200, [
            'user' => new UserAccountResource($user->fresh()),
        ]);
    }

    /**
     * Paginated admin/staff audit log viewer.
     * GET /api/admin/audit-logs
     */
    public function auditLogs(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 25), 100));

        $query = AdminAuditLog::query()->with('actor:id,username,email')->orderBy('created_at', 'desc');

        if ($request->filled('action')) {
            $query->where('action', $request->input('action'));
        }
        if ($request->filled('actor_id')) {
            $query->where('actor_id', (int) $request->input('actor_id'));
        }
        if ($request->filled('outcome')) {
            $query->where('outcome', $request->input('outcome'));
        }
        if ($request->filled('target_type')) {
            $query->where('target_type', $request->input('target_type'));
        }

        $logs = $query->paginate($perPage);

        return $this->respondWithSuccess('Audit logs retrieved successfully', 200, [
            'logs' => $logs->items(),
            'pagination' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
                'has_more_pages' => $logs->hasMorePages(),
            ],
        ]);
    }
}
