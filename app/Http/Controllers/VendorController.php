<?php

namespace App\Http\Controllers;

use App\Models\Vendor;
use App\Scopes\TenantScope;
use App\Services\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class VendorController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Vendor::class);

        $search = trim((string) $request->input('search', $request->input('q', '')));
        $cityFilter = trim((string) $request->input('city', ''));
        $stateFilter = trim((string) $request->input('state', ''));
        $statusFilter = strtoupper(trim((string) $request->input('status', 'ALL')));

        $query = Vendor::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('company_name', 'like', "%{$search}%")
                    ->orWhere('vendor_code', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('gstin', 'like', "%{$search}%")
                    ->orWhere('pan', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('state', 'like', "%{$search}%");
            });
        }

        if ($cityFilter !== '' && strtoupper($cityFilter) !== 'ALL') {
            $query->where('city', $cityFilter);
        }

        if ($stateFilter !== '' && strtoupper($stateFilter) !== 'ALL') {
            $query->where('state', $stateFilter);
        }

        if ($statusFilter === 'ACTIVE') {
            $query->where('is_active', true);
        } elseif ($statusFilter === 'INACTIVE') {
            $query->where('is_active', false);
        }

        $vendors = $query->orderBy('company_name')
            ->paginate(12)
            ->withQueryString();

        $cities = Vendor::whereNotNull('city')
            ->where('city', '!=', '')
            ->distinct()
            ->orderBy('city')
            ->pluck('city');

        $states = Vendor::whereNotNull('state')
            ->where('state', '!=', '')
            ->distinct()
            ->orderBy('state')
            ->pluck('state');

        $metrics = [
            'total' => Vendor::count(),
            'active' => Vendor::where('is_active', true)->count(),
            'gst_registered' => Vendor::whereNotNull('gstin')->where('gstin', '!=', '')->count(),
        ];

        return view('vendors.index', compact(
            'vendors',
            'cities',
            'states',
            'metrics',
            'search',
            'cityFilter',
            'stateFilter',
            'statusFilter'
        ));
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Vendor::class);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'company_name' => 'required|string|max:150',
            'vendor_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('vendors', 'vendor_code')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:100',
            'gstin' => 'nullable|string|max:30',
            'pan' => 'nullable|string|max:30',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:1000',
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'bank_name' => 'nullable|string|max:100',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_ifsc' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
        ]);

        $code = ! empty($validated['vendor_code'])
            ? strtoupper(trim($validated['vendor_code']))
            : $this->generateUniqueVendorCode($tenantId, $validated['company_name']);

        DB::beginTransaction();
        try {
            $vendor = Vendor::create([
                'tenant_id' => $tenantId,
                'vendor_code' => $code,
                'company_name' => trim($validated['company_name']),
                'contact_person' => $validated['contact_person'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'gstin' => ! empty($validated['gstin']) ? strtoupper(trim($validated['gstin'])) : null,
                'pan' => ! empty($validated['pan']) ? strtoupper(trim($validated['pan'])) : null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'country' => $validated['country'] ?? 'India',
                'address' => $validated['address'] ?? null,
                'payment_terms_days' => $validated['payment_terms_days'] ?? 15,
                'bank_name' => $validated['bank_name'] ?? null,
                'bank_account_number' => $validated['bank_account_number'] ?? null,
                'bank_ifsc' => ! empty($validated['bank_ifsc']) ? strtoupper(trim($validated['bank_ifsc'])) : null,
                'notes' => $validated['notes'] ?? null,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]);

            DB::commit();

            return redirect()->route('vendors.index')
                ->with('success', "✓ Vendor '{$vendor->company_name}' added successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create vendor: '.$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return back()->withInput()->with('error', 'Failed to add vendor: '.$e->getMessage());
        }
    }

    public function update(Request $request, Vendor $vendor)
    {
        Gate::authorize('update', $vendor);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'company_name' => 'required|string|max:150',
            'vendor_code' => [
                'nullable',
                'string',
                'max:50',
                Rule::unique('vendors', 'vendor_code')
                    ->where(fn ($q) => $q->where('tenant_id', $tenantId))
                    ->ignore($vendor->id),
            ],
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:100',
            'gstin' => 'nullable|string|max:30',
            'pan' => 'nullable|string|max:30',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'country' => 'nullable|string|max:100',
            'address' => 'nullable|string|max:1000',
            'payment_terms_days' => 'nullable|integer|min:0|max:3650',
            'bank_name' => 'nullable|string|max:100',
            'bank_account_number' => 'nullable|string|max:50',
            'bank_ifsc' => 'nullable|string|max:30',
            'notes' => 'nullable|string|max:2000',
            'is_active' => 'nullable|boolean',
        ]);

        DB::beginTransaction();
        try {
            $updateData = [
                'company_name' => trim($validated['company_name']),
                'vendor_code' => ! empty($validated['vendor_code'])
                    ? strtoupper(trim($validated['vendor_code']))
                    : $vendor->vendor_code,
                'contact_person' => $validated['contact_person'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'gstin' => ! empty($validated['gstin']) ? strtoupper(trim($validated['gstin'])) : null,
                'pan' => ! empty($validated['pan']) ? strtoupper(trim($validated['pan'])) : null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'country' => $validated['country'] ?? ($vendor->country ?: 'India'),
                'address' => $validated['address'] ?? null,
                'payment_terms_days' => $validated['payment_terms_days'] ?? ($vendor->payment_terms_days ?? 15),
                'bank_name' => $validated['bank_name'] ?? null,
                'bank_account_number' => $validated['bank_account_number'] ?? null,
                'bank_ifsc' => ! empty($validated['bank_ifsc']) ? strtoupper(trim($validated['bank_ifsc'])) : null,
                'notes' => $validated['notes'] ?? null,
            ];

            if ($request->has('is_active')) {
                $updateData['is_active'] = $request->boolean('is_active');
            }

            $vendor->update($updateData);
            DB::commit();

            return redirect()->route('vendors.index')
                ->with('success', "✓ Vendor '{$vendor->company_name}' updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update vendor #{$vendor->public_id}: ".$e->getMessage(), [
                'exception' => $e,
                'request' => $request->all(),
            ]);

            return back()->withInput()->with('error', 'Failed to update vendor: '.$e->getMessage());
        }
    }

    public function destroy(Vendor $vendor)
    {
        Gate::authorize('delete', $vendor);

        $name = $vendor->company_name;

        DB::beginTransaction();
        try {
            $vendor->delete();
            DB::commit();

            return redirect()->route('vendors.index')
                ->with('success', "✓ Vendor '{$name}' deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete vendor #{$vendor->public_id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete vendor: '.$e->getMessage());
        }
    }

    protected function generateUniqueVendorCode(?int $tenantId, string $companyName): string
    {
        $prefix = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $companyName) ?: 'GEN', 0, 3));
        $prefix = str_pad($prefix, 3, 'X');

        do {
            $candidate = 'VEN-'.$prefix.'-'.random_int(100, 999);
            $exists = Vendor::withoutGlobalScope(TenantScope::class)
                ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
                ->where('vendor_code', $candidate)
                ->exists();
        } while ($exists);

        return $candidate;
    }
}
