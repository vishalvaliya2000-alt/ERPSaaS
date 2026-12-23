<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Lead;
use App\Models\Product;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PipelineController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $this->authorize('viewAny', Lead::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $search = trim((string) $request->query('q', ''));
        $stageFilter = strtoupper(trim((string) $request->query('stage', 'ALL')));

        // Aggregate pipeline funnel metrics across all tenant leads
        $allLeads = Lead::all(['id', 'stage', 'estimated_value']);
        $activeLeads = $allLeads->whereNotIn('stage', ['WON', 'LOST']);
        $totalPipelineValue = (float) $activeLeads->sum('estimated_value');
        $wonDealsValue = (float) $allLeads->where('stage', 'WON')->sum('estimated_value');
        $activeDealsCount = $activeLeads->count();
        $wonDealsCount = $allLeads->where('stage', 'WON')->count();
        $totalDealsCount = $allLeads->count();

        $stageCounts = $allLeads->groupBy('stage')->map->count()->all();
        $stageValues = $allLeads->groupBy('stage')->map(fn ($grp) => (float) $grp->sum('estimated_value'))->all();

        $query = Lead::with(['followups', 'convertedCustomer'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('company_name', 'like', "%{$search}%")
                    ->orWhere('contact_person', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('state', 'like', "%{$search}%")
                    ->orWhere('interested_products', 'like', "%{$search}%");
            });
        }

        if ($stageFilter !== 'ALL' && in_array($stageFilter, ['LEAD', 'SAMPLE_REQUESTED', 'QUOTATION_SENT', 'NEGOTIATION', 'WON', 'LOST'], true)) {
            $query->where('stage', $stageFilter);
        }

        $leads = $query->paginate(15)->withQueryString();
        $products = Product::where('is_active', true)->orderBy('product_name')->get();

        $stageDefinitions = [
            [
                'id' => 'LEAD',
                'step' => 1,
                'label' => 'New Inquiries & RFQs',
                'description' => 'Initial buyer interest, grades & volume inquiry',
                'icon' => '📥',
                'color' => 'slate',
            ],
            [
                'id' => 'SAMPLE_REQUESTED',
                'step' => 2,
                'label' => 'Sample Trials & Lab COA',
                'description' => '100g-500g sample in transit, sensory & lab trial',
                'icon' => '🧪',
                'color' => 'amber',
            ],
            [
                'id' => 'QUOTATION_SENT',
                'step' => 3,
                'label' => 'Rate Quotation & Proforma',
                'description' => 'Formal rate per KG, GST & delivery terms submitted',
                'icon' => '📄',
                'color' => 'blue',
            ],
            [
                'id' => 'NEGOTIATION',
                'step' => 4,
                'label' => 'Commercial Negotiation',
                'description' => 'Final pricing, 30-day credit / payment terms & PO draft',
                'icon' => '🤝',
                'color' => 'orange',
            ],
            [
                'id' => 'WON',
                'step' => 5,
                'label' => 'Closed Won & Customer',
                'description' => 'Commercial PO confirmed and converted to active account',
                'icon' => '🏆',
                'color' => 'emerald',
            ],
        ];

        return view('pipeline.index', compact(
            'leads',
            'products',
            'search',
            'stageFilter',
            'totalPipelineValue',
            'wonDealsValue',
            'activeDealsCount',
            'wonDealsCount',
            'totalDealsCount',
            'stageCounts',
            'stageValues',
            'stageDefinitions'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', Lead::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:30',
            'email' => 'nullable|email|max:255',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'product_name' => 'nullable|string|max:255',
            'quantity_mt' => 'nullable|numeric|min:0',
            'target_rate_per_kg' => 'nullable|numeric|min:0',
            'estimated_value' => 'nullable|numeric|min:0',
            'stage' => 'nullable|in:LEAD,SAMPLE_REQUESTED,QUOTATION_SENT,NEGOTIATION,WON,LOST',
            'priority' => 'nullable|in:URGENT,HIGH,MEDIUM,LOW',
            'next_action' => 'nullable|string|max:255',
            'next_action_date' => 'nullable|date',
            'notes' => 'nullable|string',
        ]);

        $qtyMt = ! empty($validated['quantity_mt']) ? (float) $validated['quantity_mt'] : 0;
        $rateKg = ! empty($validated['target_rate_per_kg']) ? (float) $validated['target_rate_per_kg'] : 0;

        $calcValue = $qtyMt > 0 && $rateKg > 0
            ? ($qtyMt * 1000 * $rateKg)
            : (! empty($validated['estimated_value']) ? (float) $validated['estimated_value'] : 0);

        $prodDesc = $validated['product_name'] ?? 'Dehydrated Spices';
        if ($qtyMt > 0) {
            $prodDesc = "{$qtyMt} MT {$prodDesc}".($rateKg > 0 ? " @ ₹{$rateKg}/KG" : '');
        }

        $nextAction = ! empty($validated['next_action']) ? trim($validated['next_action']) : 'Follow up on buyer inquiry';

        DB::beginTransaction();
        try {
            $lead = Lead::create([
                'tenant_id' => $tenantId,
                'company_name' => $validated['company_name'],
                'contact_person' => $validated['contact_person'] ?? null,
                'phone' => $validated['phone'] ?? null,
                'whatsapp' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? 'Gujarat',
                'interested_products' => $prodDesc,
                'estimated_value' => $calcValue,
                'stage' => $validated['stage'] ?? 'LEAD',
                'priority' => $validated['priority'] ?? 'HIGH',
                'next_action' => $nextAction,
                'next_action_date' => ! empty($validated['next_action_date']) ? Carbon::parse($validated['next_action_date']) : Carbon::now()->addDays(2),
                'notes' => $validated['notes'] ?? null,
            ]);

            FollowupTask::create([
                'tenant_id' => $tenantId,
                'lead_id' => $lead->id,
                'type' => 'LEAD_NURTURING',
                'reason' => "Deal Follow-up: {$lead->company_name}",
                'next_action' => $nextAction,
                'priority' => $validated['priority'] ?? 'HIGH',
                'due_date' => ! empty($validated['next_action_date']) ? Carbon::parse($validated['next_action_date']) : Carbon::now()->addDays(2),
                'status' => 'PENDING',
            ]);

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'lead_public_id' => $lead->public_id,
                    'stage' => $lead->stage,
                ]);
            }

            return back()->with('success', "Commercial prospect {$lead->company_name} registered successfully!");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to register pipeline deal: '.$e->getMessage(), [
                'exception' => $e,
            ]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to create deal: '.$e->getMessage()], 500);
            }

            return back()->withInput()->with('error', 'Failed to register prospect: '.$e->getMessage());
        }
    }

    public function updateStage(Request $request, Lead $lead)
    {
        $this->authorize('update', $lead);

        $validated = $request->validate([
            'stage' => 'required|in:LEAD,SAMPLE_REQUESTED,QUOTATION_SENT,NEGOTIATION,WON,LOST',
            'next_action' => 'nullable|string|max:255',
            'next_action_date' => 'nullable|date',
        ]);

        $oldStage = $lead->stage;
        $newStage = $validated['stage'];

        DB::beginTransaction();
        try {
            $lead->stage = $newStage;

            if (! empty($validated['next_action'])) {
                $lead->next_action = $validated['next_action'];
                if (! empty($validated['next_action_date'])) {
                    $lead->next_action_date = Carbon::parse($validated['next_action_date']);
                }
            }
            $lead->save();

            if (! empty($validated['next_action'])) {
                FollowupTask::create([
                    'tenant_id' => $lead->tenant_id,
                    'lead_id' => $lead->id,
                    'customer_id' => $lead->converted_customer_id,
                    'type' => 'LEAD_NURTURING',
                    'reason' => "Stage changed from {$oldStage} to {$newStage}",
                    'next_action' => $lead->next_action,
                    'priority' => 'HIGH',
                    'due_date' => $lead->next_action_date ?: Carbon::now()->addDays(2),
                    'status' => 'PENDING',
                ]);
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'lead_public_id' => $lead->public_id,
                    'stage' => $lead->stage,
                ]);
            }

            return back()->with('success', "Deal stage updated to {$newStage}");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to update stage for lead #{$lead->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to update deal stage: '.$e->getMessage()], 500);
            }

            return back()->with('error', 'Failed to update deal stage: '.$e->getMessage());
        }
    }

    public function convertToCustomer(Request $request, Lead $lead)
    {
        $this->authorize('convert', $lead);
        $this->authorize('create', Customer::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $validated = $request->validate([
            'gst_number' => 'nullable|string|max:20',
            'payment_terms_days' => 'nullable|integer|min:0|max:365',
        ]);

        if ($lead->converted_customer_id) {
            $existingCustomer = Customer::where('tenant_id', $tenantId)->find($lead->converted_customer_id);
            if ($existingCustomer) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'success' => true,
                        'customer_public_id' => $existingCustomer->public_id,
                        'redirect_url' => route('customers.show', $existingCustomer),
                    ]);
                }

                return redirect()->route('customers.show', $existingCustomer)
                    ->with('info', "{$lead->company_name} is already converted to an active customer.");
            }
        }

        DB::beginTransaction();
        try {
            $customerCode = Customer::generateNextCode($tenantId);

            $customer = Customer::create([
                'tenant_id' => $tenantId,
                'salesperson_id' => auth()->id(),
                'customer_code' => $customerCode,
                'company_name' => $lead->company_name,
                'trade_name' => $lead->company_name,
                'primary_contact_person' => $lead->contact_person,
                'primary_phone' => $lead->phone,
                'primary_email' => $lead->email,
                'city' => $lead->city ?: 'Mahuva',
                'state' => $lead->state ?: 'Gujarat',
                'gst_number' => $validated['gst_number'] ?? null,
                'payment_terms_days' => (int) ($validated['payment_terms_days'] ?? 30),
                'stage' => 'FIRST_ORDER',
                'health_score' => 'HEALTHY',
                'status' => 'Active',
                'notes' => 'Converted from CRM Commercial Lead. '.($lead->notes ?? ''),
            ]);

            if ($lead->contact_person || $lead->phone) {
                Contact::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $customer->id,
                    'name' => $lead->contact_person ?: $lead->company_name,
                    'phone' => $lead->phone,
                    'email' => $lead->email,
                    'is_primary' => true,
                ]);
            }

            $lead->converted_customer_id = $customer->id;
            $lead->stage = 'WON';
            $lead->save();

            ActivityLog::create([
                'tenant_id' => $tenantId,
                'customer_id' => $customer->id,
                'activity_type' => 'DEAL_CONVERSION',
                'title' => "🎉 Won & Converted: {$lead->company_name}",
                'description' => 'Commercial deal of '.formatINR($lead->estimated_value).' converted into active client profile.',
            ]);

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'customer_public_id' => $customer->public_id,
                    'redirect_url' => route('customers.show', $customer),
                ]);
            }

            return redirect()->route('customers.show', $customer)
                ->with('success', "🎉 Deal Closed Won! {$lead->company_name} is now an active Customer account.");
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to convert lead #{$lead->id} to customer: ".$e->getMessage(), [
                'exception' => $e,
            ]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to convert deal to customer: '.$e->getMessage()], 500);
            }

            return back()->with('error', 'Failed to convert lead to customer: '.$e->getMessage());
        }
    }

    public function logActivity(Request $request, Lead $lead)
    {
        $this->authorize('update', $lead);

        $validated = $request->validate([
            'notes' => 'required|string',
            'next_action' => 'nullable|string|max:255',
            'next_action_date' => 'nullable|date',
        ]);

        DB::beginTransaction();
        try {
            if (! empty($validated['next_action'])) {
                $lead->next_action = $validated['next_action'];
                if (! empty($validated['next_action_date'])) {
                    $lead->next_action_date = Carbon::parse($validated['next_action_date']);
                }
                $lead->save();

                FollowupTask::create([
                    'tenant_id' => $lead->tenant_id,
                    'lead_id' => $lead->id,
                    'customer_id' => $lead->converted_customer_id,
                    'type' => 'LEAD_NURTURING',
                    'reason' => 'Communication note logged: '.substr($validated['notes'], 0, 50),
                    'next_action' => $validated['next_action'],
                    'due_date' => $lead->next_action_date ?: Carbon::now()->addDays(2),
                    'status' => 'PENDING',
                ]);
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'lead_public_id' => $lead->public_id,
                ]);
            }

            return back()->with('success', 'Communication note recorded successfully!');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to log activity for lead #{$lead->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);

            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to log note: '.$e->getMessage()], 500);
            }

            return back()->with('error', 'Failed to log note: '.$e->getMessage());
        }
    }
}
