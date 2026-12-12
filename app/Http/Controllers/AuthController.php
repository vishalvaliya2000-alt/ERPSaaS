<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class AuthController extends Controller
{
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->intended(route('dashboard'));
        }

        return view('auth.login');
    }

    public function showRegister()
    {
        if (Auth::check()) {
            return redirect()->intended(route('dashboard'));
        }

        return view('auth.register');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $remember = $request->boolean('remember');

        if (Auth::attempt($credentials, $remember)) {
            $user = Auth::user();

            if (! $user->is_active) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return back()->withErrors([
                    'email' => 'Your account has been deactivated. Please contact the administrator.',
                ]);
            }

            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'))->with('success', 'Welcome back, '.$user->name.'!');
        }

        return back()->withInput($request->only('email', 'remember'))->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ]);
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
            'company_name' => ['required', 'string', 'max:150'],
            'industry' => ['required', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'gstin' => ['nullable', 'string', 'max:20'],
        ]);

        // Generate default document prefixes based on company name
        $rawPrefix = strtoupper(preg_replace('/[^A-Za-z]/', '', $validated['company_name']));
        $prefix = substr($rawPrefix, 0, 3) ?: 'ERP';

        // 1. Create Tenant (New Business Workspace) - Zero Dummy Data
        $tenant = Tenant::create([
            'name' => trim($validated['company_name']),
            'slug' => Str::slug($validated['company_name']).'-'.Str::lower(Str::random(6)),
            'tagline' => 'GST Billing, Inventory & Operations',
            'industry' => $validated['industry'],
            'currency_code' => 'INR',
            'currency_symbol' => '₹',
            'tax_id_label' => 'GSTIN',
            'tax_id_number' => ! empty($validated['gstin']) ? strtoupper(trim($validated['gstin'])) : null,
            'email' => strtolower(trim($validated['email'])),
            'phone' => trim($validated['phone']),
            'city' => ! empty($validated['city']) ? trim($validated['city']) : null,
            'state' => ! empty($validated['state']) ? trim($validated['state']) : 'Gujarat',
            'country' => 'India',
            'invoice_prefix' => $prefix.'-INV',
            'quotation_prefix' => $prefix.'-QUO',
            'po_prefix' => $prefix.'-PO',
            'shipment_prefix' => $prefix.'-SHP',
            'plan' => 'GROWTH_ENTERPRISE',
            'is_active' => true,
        ]);

        // 2. Create User Account for Business Owner
        $user = User::provision([
            'name' => trim($validated['name']),
            'email' => strtolower(trim($validated['email'])),
            'phone' => trim($validated['phone']),
            'password' => Hash::make($validated['password']),
            'designation' => 'Business Owner / Managing Director',
        ], [
            'tenant_id' => $tenant->id,
            'role' => 'OWNER',
            'is_active' => true,
        ]);

        // Attach to pivot table for consistency
        $tenant->users()->attach($user->id, [
            'role' => 'OWNER',
            'is_default' => true,
        ]);

        // Assign authoritative Spatie role immediately on registration
        Role::firstOrCreate(['name' => 'OWNER', 'guard_name' => 'web']);
        $user->syncRoles(['OWNER']);

        // 3. Authenticate User immediately
        Auth::login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard')->with('success', "🎉 Welcome to your new business ERP, {$user->name}! Workspace '{$tenant->name}' is ready.");
    }

    public function logout(Request $request)
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'You have been logged out securely.');
    }

    public function profile()
    {
        $this->requireTenantContext();
        $user = Auth::user()->load('passkeys');

        return view('auth.profile', compact('user'));
    }

    public function updateProfile(Request $request)
    {
        $this->requireTenantContext();
        $user = Auth::user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'designation' => ['nullable', 'string', 'max:100'],
        ]);

        $user->update($validated);

        return back()->with('success', 'Profile updated successfully.');
    }

    public function updatePassword(Request $request)
    {
        $this->requireTenantContext();
        $user = Auth::user();

        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save();

        return back()->with('success', 'Password updated successfully.');
    }
}
