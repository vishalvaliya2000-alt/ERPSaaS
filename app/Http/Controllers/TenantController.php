<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use App\Services\ColorPaletteService;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class TenantController extends Controller
{
    public function settings()
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageSettings', $tenant);

        return view('organization.settings', compact('tenant'));
    }

    public function updateSettings(Request $request)
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageSettings', $tenant);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'tagline' => 'nullable|string|max:255',
            'industry' => 'nullable|string|max:100',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
            'remove_logo' => 'nullable|boolean',
            'primary_color' => 'nullable|string|max:20',
            'accent_color' => 'nullable|string|max:20',
            'currency_code' => 'required|string|max:10',
            'currency_symbol' => 'required|string|max:10',
            'tax_id_label' => 'required|string|max:50',
            'tax_id_number' => 'nullable|string|max:50',
            'pan_number' => 'nullable|string|max:50',
            'iec_code' => 'nullable|string|max:50',
            'lut_arn' => 'nullable|string|max:100',
            'fssai_number' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:100',
            'phone' => 'nullable|string|max:50',
            'website' => 'nullable|url|max:150',
            'address_line' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'pincode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'bank_name' => 'nullable|string|max:100',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_ifsc_code' => 'nullable|string|max:50',
            'bank_swift_code' => 'nullable|string|max:50',
            'bank_branch' => 'nullable|string|max:100',
            'invoice_prefix' => 'required|string|max:20',
            'quotation_prefix' => 'required|string|max:20',
            'po_prefix' => 'required|string|max:20',
            'shipment_prefix' => 'required|string|max:20',
        ]);

        DB::beginTransaction();
        try {
            // 1. Handle Logo Upload or Removal
            $publicDisk = function_exists('publicAssetStorageDisk') ? publicAssetStorageDisk() : 'public';

            if ($request->boolean('remove_logo')) {
                if ($tenant->logo_url) {
                    $relativeLogo = Tenant::extractLogoStorageKey($tenant->logo_url, $publicDisk);
                    if ($relativeLogo !== null) {
                        $disk = resolvePublicAssetStorageDisk($relativeLogo);
                        if (Storage::disk($disk)->exists($relativeLogo)) {
                            Storage::disk($disk)->delete($relativeLogo);
                        }
                    }
                }
                $tenant->logo_url = null;
            } elseif ($request->hasFile('logo')) {
                $file = $request->file('logo');
                $disk = $publicDisk;
                $path = $file->store('logos', $disk);
                $tenant->logo_url = $disk === 'public' ? ('storage/'.$path) : Storage::disk($disk)->url($path);

                // If user didn't explicitly specify custom colors, auto-extract from newly uploaded logo
                if (! $request->filled('primary_color')) {
                    $extracted = ColorPaletteService::extractFromImage($file->getPathname());
                    $validated['primary_color'] = $extracted['primary_color'];
                    $validated['accent_color'] = $extracted['accent_color'];
                }
            }

            // 2. Handle Theme Settings
            $settings = $tenant->settings ?? [];
            if ($request->filled('primary_color') || isset($validated['primary_color'])) {
                $primary = $validated['primary_color'] ?? $request->input('primary_color');
                $accent = $validated['accent_color'] ?? $request->input('accent_color') ?: '#70c040';
                $settings['theme'] = [
                    'primary_color' => $primary,
                    'accent_color' => $accent,
                    'shades' => ColorPaletteService::generateShades($primary),
                    'updated_at' => now()->toIso8601String(),
                ];
            }
            $tenant->settings = $settings;

            // Remove non-column inputs before updating
            unset($validated['logo'], $validated['remove_logo'], $validated['primary_color'], $validated['accent_color']);

            $tenant->fill($validated);
            $tenant->save();

            DB::commit();

            return back()->with('success', "✓ Organization profile, logo & brand theme updated for {$tenant->name}!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to update tenant settings: '.$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to update organization settings'));
        }
    }

    public function team()
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageTeam', $tenant);

        $members = User::with('roles')
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        return view('organization.team', compact('tenant', 'members'));
    }

    public function inviteMember(Request $request)
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageTeam', $tenant);

        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'email' => 'required|email|max:150|unique:users,email',
            'phone' => 'nullable|string|max:30',
            'role' => 'required|in:OWNER,ADMIN,MANAGING_DIRECTOR,SALES,DISPATCH,ACCOUNTS,VIEWER',
            'password' => ['required', 'string', Password::default()],
        ]);

        Gate::authorize('inviteRole', [$tenant, $validated['role']]);

        DB::beginTransaction();
        try {
            $user = User::provision([
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password']),
            ], [
                'tenant_id' => $tenant->id,
                'role' => $validated['role'],
                'is_active' => true,
            ]);

            Role::firstOrCreate(['name' => $validated['role'], 'guard_name' => 'web']);
            $user->syncRoles([$validated['role']]);
            $tenant->users()->syncWithoutDetaching([
                $user->id => [
                    'role' => $validated['role'],
                    'is_default' => true,
                ],
            ]);

            DB::commit();

            return back()->with('success', "✓ Team member {$user->name} created for {$tenant->name} with role {$validated['role']}!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to invite team member: '.$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to add team member'));
        }
    }

    public function removeMember($userId)
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageTeam', $tenant);

        $currentUser = auth()->user();
        $targetUser = User::where('tenant_id', $tenant->id)->findOrFail($userId);

        if ((int) $targetUser->id === (int) $currentUser->id) {
            return back()->with('error', 'You cannot remove your own active account.');
        }

        Gate::authorize('removeMember', [$tenant, $targetUser]);

        DB::beginTransaction();
        try {
            $targetUser->delete();

            DB::commit();

            return back()->with('success', "✓ User removed from {$tenant->name}.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to remove team member #{$userId}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to remove team member'));
        }
    }

    /**
     * Serve an active tenant's public brand logo strictly from logos/ across local public or B2/S3.
     * Supports both legacy 'storage/logos/...' DB values and full B2/S3 URLs without requiring
     * anonymous B2 bucket permissions and never exposes confidential document directories.
     */
    public function logo(int $tenantId)
    {
        $tenant = Tenant::where('is_active', true)->findOrFail($tenantId);
        $key = Tenant::extractLogoStorageKey($tenant->logo_url);

        if ($key === null) {
            abort(404, 'Organization logo not found.');
        }

        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $allowedMimeMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
        ];

        if (! isset($allowedMimeMap[$ext])) {
            abort(404, 'Organization logo format is not supported.');
        }

        $disk = resolvePublicAssetStorageDisk($key);
        if (! Storage::disk($disk)->exists($key)) {
            abort(404, 'Organization logo file not found in storage.');
        }

        $stream = Storage::disk($disk)->readStream($key);
        if (! is_resource($stream)) {
            abort(404, 'Organization logo stream unavailable.');
        }

        $headers = [
            'Content-Type' => $allowedMimeMap[$ext],
            'Content-Disposition' => 'inline; filename="'.addslashes(basename($key)).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ];

        if ($ext === 'svg') {
            $headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, $headers);
    }
}
