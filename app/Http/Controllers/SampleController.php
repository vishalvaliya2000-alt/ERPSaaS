<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Product;
use App\Models\Sample;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class SampleController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', Sample::class);

        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'ALL');

        $query = Sample::with(['customer', 'product'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('sample_number', 'like', "%{$search}%")
                    ->orWhere('awb_number', 'like', "%{$search}%")
                    ->orWhere('courier_provider', 'like', "%{$search}%")
                    ->orWhere('remarks', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('company_name', 'like', "%{$search}%"))
                    ->orWhereHas('product', function ($pq) use ($search) {
                        $pq->where('product_name', 'like', "%{$search}%")
                            ->orWhere('product_code', 'like', "%{$search}%");
                    });
            });
        }

        if ($status !== '' && $status !== 'ALL') {
            $query->where('delivery_status', $status);
        }

        $samples = $query->paginate(12)->withQueryString();
        $customers = Customer::orderBy('company_name')->get();
        $leads = Lead::orderByDesc('created_at')->get();
        $products = Product::where('is_active', true)->orderBy('product_code')->get();

        $metrics = [
            'total' => Sample::count(),
            'in_transit' => Sample::whereIn('delivery_status', ['PREPARED', 'DISPATCHED', 'IN_TRANSIT'])->count(),
            'approved' => Sample::where('delivery_status', 'APPROVED')->count(),
        ];

        return view('samples.index', compact('samples', 'customers', 'leads', 'products', 'search', 'status', 'metrics'));
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Sample::class);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'customer_id' => [
                'nullable',
                Rule::exists('customers', 'id')->where('tenant_id', $tenantId),
            ],
            'product_id' => [
                'required',
                Rule::exists('products', 'id')->where('tenant_id', $tenantId),
            ],
            'quantity' => 'required|numeric|min:0.01',
            'uom' => 'nullable|string|max:20',
            'courier_provider' => 'nullable|string|max:100',
            'awb_number' => 'nullable|string|max:100',
            'remarks' => 'nullable|string|max:2000',
            'next_action' => 'nullable|string|max:255',
        ]);

        DB::beginTransaction();
        try {
            $yearPrefix = 'SMP-'.date('Y').'-';
            do {
                $sampleNumber = $yearPrefix.str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
            } while (Sample::where('tenant_id', $tenantId)->where('sample_number', $sampleNumber)->exists());

            $sample = Sample::create([
                'tenant_id' => $tenantId,
                'sample_number' => $sampleNumber,
                'customer_id' => $validated['customer_id'] ?? null,
                'product_id' => $validated['product_id'],
                'quantity' => $validated['quantity'],
                'uom' => ! empty($validated['uom']) ? strtoupper(trim($validated['uom'])) : 'KG',
                'courier_provider' => ! empty($validated['courier_provider']) ? trim($validated['courier_provider']) : 'DTDC Express',
                'awb_number' => $validated['awb_number'] ?? null,
                'delivery_status' => 'IN_TRANSIT',
                'remarks' => $validated['remarks'] ?? null,
                'next_action' => $validated['next_action'] ?? 'Follow up for sensory and solubility lab feedback',
                'next_action_date' => Carbon::today()->addDays(5),
            ]);

            DB::commit();

            return back()->with('success', "✓ Sample {$sample->sample_number} dispatched successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create sample dispatch: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to dispatch sample: '.$e->getMessage());
        }
    }

    public function update(Request $request, Sample $sample)
    {
        Gate::authorize('update', $sample);

        $tenantId = TenantManager::getTenantId();

        $validated = $request->validate([
            'customer_id' => [
                'nullable',
                Rule::exists('customers', 'id')->where('tenant_id', $tenantId),
            ],
            'product_id' => [
                'nullable',
                Rule::exists('products', 'id')->where('tenant_id', $tenantId),
            ],
            'delivery_status' => 'nullable|string|max:50',
            'feedback_rating' => 'nullable|integer|min:1|max:5',
            'customer_feedback' => 'nullable|string|max:2000',
            'remarks' => 'nullable|string|max:2000',
            'trial_status' => 'nullable|string|max:100',
            'trial_result' => 'nullable|string|max:2000',
            'next_action' => 'nullable|string|max:255',
            'courier_provider' => 'nullable|string|max:100',
            'awb_number' => 'nullable|string|max:100',
        ]);

        DB::beginTransaction();
        try {
            $sample->update($validated);
            DB::commit();

            return back()->with('success', "✓ Sample {$sample->sample_number} updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update sample #{$sample->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->withInput()->with('error', 'Failed to update sample: '.$e->getMessage());
        }
    }

    public function updateStatus(Request $request, Sample $sample)
    {
        Gate::authorize('update', $sample);

        $validated = $request->validate([
            'delivery_status' => 'nullable|string|max:50',
            'trial_status' => 'nullable|string|max:100',
            'customer_feedback' => 'nullable|string|max:2000',
            'remarks' => 'nullable|string|max:2000',
            'next_action' => 'nullable|string|max:255',
        ]);

        DB::beginTransaction();
        try {
            if (($validated['delivery_status'] ?? null) === 'DELIVERED' && $sample->delivered_at === null) {
                $validated['delivered_at'] = Carbon::now();
            }

            $sample->update($validated);
            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'sample' => $sample,
                    'message' => "Sample {$sample->sample_number} status updated.",
                ]);
            }

            return back()->with('success', "✓ Sample {$sample->sample_number} status updated successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update status for sample #{$sample->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to update sample status: '.$e->getMessage(),
                ], 500);
            }

            return back()->with('error', 'Failed to update sample status: '.$e->getMessage());
        }
    }

    public function destroy(Sample $sample)
    {
        Gate::authorize('delete', $sample);

        $num = $sample->sample_number;

        DB::beginTransaction();
        try {
            $sample->delete();
            DB::commit();

            return back()->with('success', "✓ Sample {$num} deleted successfully.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to delete sample #{$sample->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            return back()->with('error', 'Failed to delete sample: '.$e->getMessage());
        }
    }
}
