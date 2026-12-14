<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\Vendor;
use App\Services\TenantSequenceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VendorController extends Controller
{
    public function index(Request $request)
    {
        $this->requireTenantContext();

        $search = trim((string) $request->query('q', ''));
        $query = Vendor::orderBy('company_name');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('company_name', 'like', "%{$search}%")
                    ->orWhere('vendor_code', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('gstin', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        $vendors = $query->paginate(25)->withQueryString();

        return view('vendors.index', compact('vendors', 'search'));
    }

    public function store(Request $request)
    {
        $tenantId = $this->authorizeEffectiveRoles('ACCOUNTS', 'Unauthorized: You do not have permission to create vendors.');

        if ($request->filled('vendor_code')) {
            $request->merge(['vendor_code' => strtoupper(trim((string) $request->input('vendor_code')))]);
        }

        $validated = $request->validate([
            'company_name' => 'required|string|max:150',
            'vendor_code' => ['nullable', 'string', 'max:50', $this->tenantUnique('vendors', 'vendor_code', null, $tenantId)],
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:100',
            'gstin' => 'nullable|string|max:30',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'payment_terms_days' => 'nullable|integer',
            'notes' => 'nullable|string',
        ]);

        $prefixSegment = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $validated['company_name']), 0, 3)) ?: 'SUP';

        DB::beginTransaction();
        try {
            $code = ! empty($validated['vendor_code'])
                ? $validated['vendor_code']
                : TenantSequenceService::nextNumber($tenantId, 'vendors', 'vendor_code', 'VEN-'.$prefixSegment, 3);

            $vendor = Vendor::create([
                'vendor_code' => $code,
                'company_name' => $validated['company_name'],
                'contact_person' => $validated['contact_person'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'gstin' => $validated['gstin'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? 'Gujarat',
                'payment_terms_days' => $validated['payment_terms_days'] ?? 15,
                'notes' => $validated['notes'] ?? null,
                'is_active' => true,
            ]);

            DB::commit();

            return back()->with('success', "✓ Vendor '{$vendor->company_name}' added successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create vendor: '.$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to add vendor'));
        }
    }

    public function update(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles('ACCOUNTS', 'Unauthorized: You do not have permission to update vendors.');
        $vendor = Vendor::findOrFail($id);
        $this->assertSameTenant($vendor, $tenantId);

        $validated = $request->validate([
            'company_name' => 'required|string|max:150',
            'contact_person' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:100',
            'gstin' => 'nullable|string|max:30',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'payment_terms_days' => 'nullable|integer',
        ]);

        DB::beginTransaction();
        try {
            $vendor->update($validated);
            DB::commit();

            return back()->with('success', "✓ Vendor '{$vendor->company_name}' updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update vendor #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to update vendor'));
        }
    }

    public function destroy($id)
    {
        $tenantId = $this->authorizeAdminAction('Unauthorized: Only organization administrators can delete vendors.');
        $vendor = Vendor::findOrFail($id);
        $this->assertSameTenant($vendor, $tenantId);

        DB::beginTransaction();
        try {
            $vendor = Vendor::where('tenant_id', $tenantId)
                ->lockForUpdate()
                ->findOrFail($id);
            $name = $vendor->company_name;

            if (PurchaseOrder::where('tenant_id', $tenantId)->where('vendor_id', $vendor->id)->exists()) {
                DB::rollBack();

                return back()->with('error', "🚫 Disallowed: Cannot delete vendor '{$name}' because purchase orders are linked to this supplier.");
            }

            $vendor->delete();
            DB::commit();

            return back()->with('success', "✓ Vendor '{$name}' deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete vendor #{$id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to delete vendor'));
        }
    }
}
