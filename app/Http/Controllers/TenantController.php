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

class TenantController extends Controller
{
    public function settings()
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manage', $tenant);

        return view('organization.settings', compact('tenant'));
    }

    /**
     * Authenticated private streaming endpoint for organization logos.
     */
    public function logo(Tenant $tenant)
    {
        Gate::authorize('view', $tenant);

        if (empty($tenant->logo_url)) {
            abort(404, 'Organization logo not found.');
        }

        $rawPath = preg_replace('#^storage/#', '', (string) $tenant->logo_url);
        $safePath = normalizeSafeStoragePath($rawPath);
        if ($safePath === null) {
            abort(404, 'Organization logo path is invalid.');
        }

        $disk = resolveStorageDiskForFile($safePath);
        if (! Storage::disk($disk)->exists($safePath)) {
            abort(404, 'Organization logo file not found.');
        }

        $mime = Storage::disk($disk)->mimeType($safePath) ?: 'application/octet-stream';
        if (strtolower((string) $mime) === 'image/svg+xml') {
            $mime = 'application/octet-stream';
        }

        $stream = Storage::disk($disk)->readStream($safePath);
        if ($stream === false) {
            abort(404, 'Unable to read organization logo.');
        }

        $fileName = sanitizeDownloadFilename(basename($safePath), 'logo');

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.$fileName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function updateSettings(Request $request)
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manage', $tenant);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'tagline' => 'nullable|string|max:255',
            'industry' => 'nullable|string|max:100',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:4096',
            'remove_logo' => 'nullable|boolean',
            'primary_color' => 'nullable|string|max:20',
            'accent_color' => 'nullable|string|max:20',
            'reorder_alert_threshold_pct' => 'nullable|numeric|min:1|max:100',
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
            // 1. Handle Logo Upload or Removal on private storage disk (never 'public')
            if ($request->boolean('remove_logo')) {
                if ($tenant->logo_url) {
                    $relativeLogo = normalizeSafeStoragePath(preg_replace('#^storage/#', '', (string) $tenant->logo_url));
                    if ($relativeLogo !== null) {
                        $disk = resolveStorageDiskForFile($relativeLogo);
                        if (Storage::disk($disk)->exists($relativeLogo)) {
                            Storage::disk($disk)->delete($relativeLogo);
                        }
                    }
                }
                $tenant->logo_url = null;
            } elseif ($request->hasFile('logo')) {
                $file = $request->file('logo');
                $disk = appStorageDisk();
                $path = $file->store("logos/{$tenant->id}", $disk);

                // Delete previous logo file if present
                if ($tenant->logo_url) {
                    $oldLogo = normalizeSafeStoragePath(preg_replace('#^storage/#', '', (string) $tenant->logo_url));
                    if ($oldLogo !== null && $oldLogo !== $path) {
                        $oldDisk = resolveStorageDiskForFile($oldLogo);
                        if (Storage::disk($oldDisk)->exists($oldLogo)) {
                            Storage::disk($oldDisk)->delete($oldLogo);
                        }
                    }
                }

                // Store relative private storage path only; served via authenticated tenants.logo route
                $tenant->logo_url = $path;

                if (! $request->filled('primary_color')) {
                    $extracted = ColorPaletteService::extractFromImage($file->getPathname());
                    $validated['primary_color'] = $extracted['primary_color'];
                    $validated['accent_color'] = $extracted['accent_color'];
                }
            }

            // 2. Handle Theme & Reorder Alert Settings
            $settings = is_array($tenant->settings) ? $tenant->settings : [];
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

            if (array_key_exists('reorder_alert_threshold_pct', $validated) && $validated['reorder_alert_threshold_pct'] !== null && $validated['reorder_alert_threshold_pct'] !== '') {
                $settings['reorder_alert_threshold_pct'] = round((float) $validated['reorder_alert_threshold_pct'], 2);
            } elseif (! isset($settings['reorder_alert_threshold_pct'])) {
                $settings['reorder_alert_threshold_pct'] = 90;
            }

            $tenant->settings = $settings;

            // Remove non-column inputs before updating
            unset(
                $validated['logo'],
                $validated['remove_logo'],
                $validated['primary_color'],
                $validated['accent_color'],
                $validated['reorder_alert_threshold_pct']
            );

            $tenant->fill($validated);
            $tenant->save();

            DB::commit();

            return back()->with('success', "✓ Organization profile, logo & settings updated for {$tenant->name}!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to update tenant settings: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['logo']),
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to update organization settings: '.$e->getMessage()
                : 'Failed to update organization settings. Please verify your inputs and try again.';

            return back()->withInput()->with('error', $errMsg);
        }
    }

    public function team()
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageTeam', $tenant);

        $members = User::where('tenant_id', $tenant->id)->orderBy('name')->get();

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
            'password' => 'required|min:6',
        ]);

        DB::beginTransaction();
        try {
            $user = User::create([
                'tenant_id' => $tenant->id,
                'name' => trim($validated['first_name'].' '.$validated['last_name']),
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'] ?? null,
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'is_active' => true,
            ]);

            $user->assignRole($validated['role']);
            $tenant->users()->syncWithoutDetaching([
                $user->id => ['role' => $validated['role'], 'is_default' => true],
            ]);

            DB::commit();

            return back()->with('success', "✓ Team member {$user->name} created for {$tenant->name} with role {$validated['role']}!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to invite team member: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->except(['password']),
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to add team member: '.$e->getMessage()
                : 'Failed to add team member. Please try again.';

            return back()->withInput()->with('error', $errMsg);
        }
    }

    public function removeMember(User $user)
    {
        $tenant = TenantManager::getTenant();
        if (! $tenant) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        Gate::authorize('manageTeam', $tenant);

        if ((int) $user->tenant_id !== (int) $tenant->id) {
            abort(403, 'Unauthorized: User does not belong to your organization.');
        }

        $currentUser = auth()->user();

        if ((int) $user->id === (int) $currentUser->id) {
            return back()->with('error', 'You cannot remove your own active account.');
        }

        DB::beginTransaction();
        try {
            $tenant->users()->detach($user->id);
            $user->delete();

            DB::commit();

            return back()->with('success', "✓ User removed from {$tenant->name}.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to remove team member #{$user->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            $errMsg = config('app.debug')
                ? 'Failed to remove team member: '.$e->getMessage()
                : 'Failed to remove team member. Please try again.';

            return back()->with('error', $errMsg);
        }
    }
}
