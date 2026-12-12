<?php

namespace App\Http\Controllers;

use App\Services\TenantManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

abstract class Controller
{
    /**
     * Require an authenticated, active user operating within their active tenant context.
     */
    protected function requireTenantContext(): int
    {
        $user = auth()->user();
        $tenantId = TenantManager::getTenantId();

        if (! $user || ! $user->is_active || ! $tenantId || (int) $user->tenant_id !== $tenantId) {
            abort(403, 'Unauthorized: Active organization context required.');
        }

        return $tenantId;
    }

    /**
     * Require organization administrator role (OWNER, ADMIN, MANAGING_DIRECTOR).
     */
    protected function authorizeAdminAction(string $message = 'Unauthorized: Only organization administrators can perform this action.'): int
    {
        $tenantId = $this->requireTenantContext();
        $user = auth()->user();

        if (! $user->isAdmin()) {
            abort(403, $message);
        }

        return $tenantId;
    }

    /**
     * Require administrator role or one of the permitted effective Spatie/legacy roles.
     *
     * @param  string|array<int, string>  $roles
     */
    protected function authorizeEffectiveRoles(
        string|array $roles,
        string $message = 'Unauthorized: Your role does not have permission to perform this action.'
    ): int {
        $tenantId = $this->requireTenantContext();
        $user = auth()->user();

        if (! $user->isAdmin() && ! $user->hasEffectiveRole($roles)) {
            abort(403, $message);
        }

        return $tenantId;
    }

    /**
     * Require administrator role or any of the given operational permissions.
     *
     * @param  string|array<int, string>  $permissions
     */
    protected function authorizePermissionAction(
        string|array $permissions,
        string $message = 'Unauthorized: Your role lacks the required permission for this action.'
    ): int {
        $tenantId = $this->requireTenantContext();
        $user = auth()->user();

        if (! $user->isAdmin() && ! $user->hasAnyEffectivePermission((array) $permissions)) {
            abort(403, $message);
        }

        return $tenantId;
    }

    /**
     * Ensure a fetched model record explicitly belongs to the active tenant (fail closed with 404).
     */
    protected function assertSameTenant(?Model $model, ?int $tenantId = null): void
    {
        $tenantId ??= $this->requireTenantContext();

        if (! $model || empty($model->tenant_id) || (int) $model->tenant_id !== $tenantId) {
            abort(404);
        }
    }

    /**
     * Build a tenant-scoped Exists validation rule.
     */
    protected function tenantExists(string $table, string $column = 'id', ?int $tenantId = null): Exists
    {
        $tenantId ??= $this->requireTenantContext();

        return Rule::exists($table, $column)->where(fn ($q) => $q->where('tenant_id', $tenantId));
    }

    /**
     * Build a tenant-scoped Unique validation rule, optionally ignoring a record ID on update.
     */
    protected function tenantUnique(string $table, string $column, mixed $ignoreId = null, ?int $tenantId = null): Unique
    {
        $tenantId ??= $this->requireTenantContext();

        $rule = Rule::unique($table, $column)->where(fn ($q) => $q->where('tenant_id', $tenantId));

        return $ignoreId !== null ? $rule->ignore($ignoreId) : $rule;
    }

    /**
     * Return a safe user-facing exception message without exposing internal SQL or system details in production.
     */
    protected function safeExceptionMessage(\Throwable $e, string $fallbackMessage): string
    {
        return config('app.debug') ? $fallbackMessage.': '.$e->getMessage() : $fallbackMessage;
    }

    /**
     * Build a redacted request context array for error logs without secrets or CSRF tokens.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    protected function safeRequestLogContext(Request $request, array $extra = []): array
    {
        $payload = $request->except([
            'password',
            'password_confirmation',
            'current_password',
            '_token',
            '_method',
            'two_factor_secret',
            'two_factor_recovery_codes',
        ]);

        return array_merge([
            'route' => $request->route()?->getName() ?? $request->path(),
            'method' => $request->method(),
            'user_id' => auth()->id(),
            'tenant_id' => TenantManager::getTenantId(),
            'input_keys' => array_keys($payload),
        ], $extra);
    }
}
