<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        if (! Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();

        if ($user->isAdmin()) {
            return $next($request);
        }

        // Preserve DB default role ('ADMIN') when factory creates user in-memory without explicit role
        $effectiveRole = $user->role;
        if ($effectiveRole === null && $user->roles->isEmpty() && $user->exists) {
            $effectiveRole = User::whereKey($user->id)->value('role');
            if ($effectiveRole !== null && in_array(strtoupper($effectiveRole), ['ADMIN', 'OWNER', 'MANAGING_DIRECTOR'], true)) {
                return $next($request);
            }
        }

        if (! empty($roles)) {
            $normalizedRoles = array_map(fn ($r) => strtoupper(trim((string) $r)), $roles);
            $userRoleUpper = strtoupper((string) ($effectiveRole ?? ''));

            if (! $user->hasAnyRole($normalizedRoles) && ! in_array($userRoleUpper, $normalizedRoles, true)) {
                abort(403, 'Unauthorized. Your role ('.($effectiveRole ?: 'NONE').') does not have permission to access this section.');
            }
        }

        return $next($request);
    }
}
