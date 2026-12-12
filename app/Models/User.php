<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements PasskeyUser
{
    use HasFactory, HasRoles, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'designation',
        'phone',
    ];

    /**
     * Provision a user with explicit privileged attributes outside public mass-assignment.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $privileged
     */
    public static function provision(array $attributes, array $privileged = []): self
    {
        $user = new self($attributes);
        if ($privileged !== []) {
            $user->forceFill($privileged);
        }
        $user->save();

        return $user;
    }

    protected $attributes = [
        'is_active' => true,
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'tenant_id');
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_user')
            ->withPivot('role', 'is_default')
            ->withTimestamps();
    }

    public function getFirstNameAttribute(): string
    {
        $parts = explode(' ', trim($this->name ?? 'User'));

        return $parts[0] ?? 'User';
    }

    public function getInitialsAttribute(): string
    {
        $name = trim($this->name ?? 'RD');
        $parts = explode(' ', $name);
        if (count($parts) >= 2) {
            return strtoupper(substr($parts[0], 0, 1).substr($parts[count($parts) - 1], 0, 1));
        }

        return strtoupper(substr($name, 0, 2));
    }

    /**
     * Authoritative role resolution order (matching organization team display).
     *
     * @var array<int, string>
     */
    public const ROLE_PRECEDENCE = [
        'OWNER',
        'ADMIN',
        'MANAGING_DIRECTOR',
        'SALES',
        'DISPATCH',
        'ACCOUNTS',
        'VIEWER',
    ];

    /**
     * Legacy role permission map used ONLY when a user has zero Spatie roles/permissions assigned.
     *
     * @var array<string, array<int, string>>
     */
    private const LEGACY_ROLE_PERMISSIONS = [
        'OWNER' => ['*'],
        'ADMIN' => ['*'],
        'MANAGING_DIRECTOR' => ['*'],
        'SALES' => ['view-dashboard', 'manage-orders', 'manage-customers', 'export-excel'],
        'DISPATCH' => ['view-dashboard', 'manage-shipments', 'manage-orders', 'export-excel'],
        'ACCOUNTS' => ['view-dashboard', 'manage-invoices', 'manage-customers', 'export-excel'],
        'VIEWER' => ['view-dashboard'],
    ];

    /**
     * Resolve authoritative Spatie roles once cleanly.
     *
     * @return Collection<int, Role>
     */
    private function resolveAssignedSpatieRoles()
    {
        return $this->relationLoaded('roles') ? $this->roles : $this->roles()->get();
    }

    /**
     * Authoritative effective role string.
     * When Spatie roles exist, they are the sole source of truth and stale legacy `users.role` is ignored.
     */
    public function getEffectiveRoleAttribute(): string
    {
        $assigned = $this->resolveAssignedSpatieRoles();

        if ($assigned->isNotEmpty()) {
            $names = $assigned->pluck('name')->map(fn ($r) => strtoupper((string) $r))->all();
            foreach (self::ROLE_PRECEDENCE as $candidate) {
                if (in_array($candidate, $names, true)) {
                    return $candidate;
                }
            }

            return $names[0] ?? 'VIEWER';
        }

        $legacy = strtoupper(trim((string) ($this->role ?? '')));

        return $legacy !== '' ? $legacy : 'VIEWER';
    }

    /**
     * Check whether the user holds at least one of the given effective roles.
     * Fail-closed: if Spatie roles are assigned, never fall back to legacy `users.role`.
     *
     * @param  string|array<int, string>  $roles
     */
    public function hasEffectiveRole(string|array $roles): bool
    {
        $targets = array_values(array_filter(array_map(
            static fn ($r) => strtoupper(trim((string) $r)),
            (array) $roles
        )));

        if (empty($targets)) {
            return false;
        }

        $assigned = $this->resolveAssignedSpatieRoles();
        if ($assigned->isNotEmpty()) {
            $names = $assigned->pluck('name')->map(fn ($r) => strtoupper((string) $r))->all();

            return count(array_intersect($names, $targets)) > 0;
        }

        return in_array(strtoupper(trim((string) ($this->role ?? ''))), $targets, true);
    }

    /**
     * Check whether the user holds a specific operational permission.
     * Fail-closed: when Spatie roles or direct permissions exist, only Spatie is consulted.
     */
    public function hasEffectivePermission(string $permission): bool
    {
        $assigned = $this->resolveAssignedSpatieRoles();
        $hasDirectPermissions = ($this->relationLoaded('permissions') && $this->permissions->isNotEmpty())
            || $this->permissions()->exists();

        if ($assigned->isNotEmpty() || $hasDirectPermissions) {
            if ($this->hasEffectiveRole(['OWNER', 'ADMIN', 'MANAGING_DIRECTOR'])) {
                return true;
            }

            try {
                return $this->hasPermissionTo($permission);
            } catch (PermissionDoesNotExist $e) {
                return false;
            }
        }

        $legacyRole = strtoupper(trim((string) ($this->role ?? '')));
        $legacyPerms = self::LEGACY_ROLE_PERMISSIONS[$legacyRole] ?? [];

        return in_array('*', $legacyPerms, true) || in_array($permission, $legacyPerms, true);
    }

    /**
     * Check whether the user holds any of the given operational permissions.
     *
     * @param  array<int, string>  $permissions
     */
    public function hasAnyEffectivePermission(array $permissions): bool
    {
        foreach ($permissions as $permission) {
            if ($this->hasEffectivePermission($permission)) {
                return true;
            }
        }

        return false;
    }

    // Role Checks (authoritative Spatie-first, legacy fallback only when no Spatie roles assigned)
    public function isAdmin(): bool
    {
        return $this->hasEffectiveRole(['ADMIN', 'OWNER', 'MANAGING_DIRECTOR']);
    }

    public function isSales(): bool
    {
        return $this->hasEffectiveRole('SALES');
    }

    public function isDispatch(): bool
    {
        return $this->hasEffectiveRole('DISPATCH');
    }

    public function isAccounts(): bool
    {
        return $this->hasEffectiveRole('ACCOUNTS');
    }
}
