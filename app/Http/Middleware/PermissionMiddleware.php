<?php

namespace App\Http\Middleware;

use App\Models\AdminAuditLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class PermissionMiddleware
{
    /**
     * Authorize requests against one or more pipe-separated permission slugs.
     */
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'status' => 'fail',
                'status_code' => 401,
                'message' => 'Unauthenticated. Please login to continue.',
            ], 401);
        }

        if (!$user->isActive()) {
            Auth::guard('web')->logout();
            return response()->json([
                'success' => false,
                'status' => 'fail',
                'status_code' => 403,
                'message' => 'Forbidden: This account has been deactivated.',
            ], 403);
        }

        $requiredPermissions = array_values(array_filter(array_map('trim', explode('|', $permissions))));

        foreach ($requiredPermissions as $permission) {
            if ($user->hasPermission($permission)) {
                return $next($request);
            }
        }

        Log::warning('Permission authorization failed', [
            'user_id' => $user->id,
            'required_permissions' => $requiredPermissions,
            'endpoint' => $request->path(),
        ]);

        AdminAuditLog::record(
            action: 'authorization.denied',
            actorId: $user->id,
            targetType: 'route',
            targetId: $request->method() . ' /' . ltrim($request->path(), '/'),
            outcome: 'denied',
            metadata: ['required_permissions' => $requiredPermissions],
            ipAddress: $request->ip()
        );

        return response()->json([
            'success' => false,
            'status' => 'fail',
            'status_code' => 403,
            'message' => 'Forbidden: You do not have permission to perform this action.',
        ], 403);
    }
}
