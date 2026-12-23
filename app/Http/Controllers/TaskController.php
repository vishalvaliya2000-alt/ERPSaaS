<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Lead;
use App\Models\SalesOrder;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request)
    {
        $this->authorize('viewAny', FollowupTask::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $status = strtoupper(trim((string) $request->query('status', 'PENDING')));
        $priority = strtoupper(trim((string) $request->query('priority', 'ALL')));
        $search = trim((string) $request->query('q', ''));

        $pendingCount = FollowupTask::where('status', 'PENDING')->count();
        $completedCount = FollowupTask::where('status', 'COMPLETED')->count();
        $overdueCount = FollowupTask::where('status', 'PENDING')->where('due_date', '<', Carbon::today())->count();

        $query = FollowupTask::with(['customer', 'lead'])
            ->orderBy('due_date')
            ->orderByDesc('id');

        if ($status !== 'ALL' && in_array($status, ['PENDING', 'COMPLETED', 'SNOOZED', 'CANCELLED'], true)) {
            $query->where('status', $status);
        }

        if ($priority !== 'ALL' && in_array($priority, ['URGENT', 'HIGH', 'MEDIUM', 'LOW'], true)) {
            $query->where('priority', $priority);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('reason', 'like', "%{$search}%")
                    ->orWhere('next_action', 'like', "%{$search}%")
                    ->orWhere('pending_item', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($cq) => $cq->where('company_name', 'like', "%{$search}%"))
                    ->orWhereHas('lead', fn ($lq) => $lq->where('company_name', 'like', "%{$search}%"));
            });
        }

        $tasks = $query->paginate(15)->withQueryString();
        $customers = Customer::orderBy('company_name')->get();
        $leads = Lead::orderBy('company_name')->get();

        return view('tasks.index', compact(
            'tasks',
            'status',
            'priority',
            'search',
            'pendingCount',
            'completedCount',
            'overdueCount',
            'customers',
            'leads'
        ));
    }

    public function store(Request $request)
    {
        $this->authorize('create', FollowupTask::class);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        if ($request->has('customer_id')) {
            $request->merge([
                'customer_id' => $this->resolveTenantRecordId(Customer::class, $request->input('customer_id'), $tenantId),
            ]);
        }
        if ($request->has('lead_id')) {
            $request->merge([
                'lead_id' => $this->resolveTenantRecordId(Lead::class, $request->input('lead_id'), $tenantId),
            ]);
        }

        $validated = $request->validate([
            'customer_name' => 'nullable|string|max:255',
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('tenant_id', $tenantId)],
            'lead_id' => ['nullable', Rule::exists('leads', 'id')->where('tenant_id', $tenantId)],
            'reason' => 'required|string',
            'next_action' => 'required|string',
            'priority' => 'nullable|in:URGENT,HIGH,MEDIUM,LOW',
            'due_date' => 'required|date',
            'type' => 'nullable|string|max:50',
        ]);

        DB::beginTransaction();
        try {
            $custId = $validated['customer_id'] ?? null;
            if (! $custId && ! empty($validated['customer_name'])) {
                $found = Customer::where('tenant_id', $tenantId)
                    ->where('company_name', 'like', "%{$validated['customer_name']}%")
                    ->first();
                if ($found) {
                    $custId = $found->id;
                }
            }

            $task = FollowupTask::create([
                'tenant_id' => $tenantId,
                'customer_id' => $custId,
                'lead_id' => $validated['lead_id'] ?? null,
                'reason' => $validated['reason'],
                'next_action' => $validated['next_action'],
                'priority' => $validated['priority'] ?? 'HIGH',
                'due_date' => Carbon::parse($validated['due_date']),
                'type' => $validated['type'] ?? 'SALES_FOLLOWUP',
                'status' => 'PENDING',
            ]);

            if ($custId) {
                ActivityLog::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $custId,
                    'activity_type' => 'NOTE',
                    'title' => "Task Scheduled: {$task->next_action}",
                    'description' => "Reason: {$task->reason} | Due: ".$task->due_date->format('d M Y'),
                ]);
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'task_public_id' => $task->public_id,
                ]);
            }

            return back()->with('success', 'Follow-up task scheduled successfully!');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create task: '.$e->getMessage(), [
                'exception' => $e,
            ]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to schedule task: '.$e->getMessage()], 500);
            }

            return back()->withInput()->with('error', 'Failed to schedule task: '.$e->getMessage());
        }
    }

    public function complete(Request $request, FollowupTask $task)
    {
        $this->authorize('complete', $task);

        $tenantId = TenantManager::getTenantId();
        if (! $tenantId) {
            abort(403, 'Unauthorized: No active tenant context.');
        }

        $validated = $request->validate([
            'outcome_notes' => 'nullable|string|max:1000',
            'needs_next_action' => 'nullable|boolean',
            'next_action' => 'nullable|string|max:255',
            'next_due_date' => 'nullable|date',
            'priority' => 'nullable|in:URGENT,HIGH,MEDIUM,LOW',
        ]);

        $outcome = $validated['outcome_notes'] ?? 'Action completed';
        $needsNext = $request->boolean('needs_next_action', true);
        $nextAction = $validated['next_action'] ?? null;
        $nextDueDate = $validated['next_due_date'] ?? null;
        $priority = $validated['priority'] ?? 'HIGH';
        $nextDue = $nextDueDate ? Carbon::parse($nextDueDate) : Carbon::now()->addDays(3);

        DB::beginTransaction();
        try {
            $task->load(['customer', 'lead']);
            $customerId = $task->customer_id;
            $leadId = $task->lead_id;
            $taskType = $task->type;
            $entityType = $task->related_entity_type;
            $entityId = $task->related_entity_id;
            $titleDesc = $task->next_action ?: $task->reason;

            $task->update([
                'status' => 'COMPLETED',
                'outcome_notes' => $outcome,
                'completed_at' => Carbon::now(),
            ]);

            if ($task->related_entity_type === 'SALES_ORDER' && $task->related_entity_id) {
                $so = SalesOrder::where('tenant_id', $tenantId)->find($task->related_entity_id);
                if ($so) {
                    $existingNotes = $so->notes ? ($so->notes.' | ') : '';
                    $so->update(['notes' => $existingNotes.$outcome]);
                }
            }

            if ($customerId) {
                ActivityLog::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $customerId,
                    'activity_type' => 'NOTE',
                    'title' => "Completed: {$titleDesc}",
                    'description' => "Outcome: {$outcome}",
                ]);
            }

            if ($needsNext && $nextAction) {
                FollowupTask::create([
                    'tenant_id' => $tenantId,
                    'customer_id' => $customerId,
                    'lead_id' => $leadId,
                    'related_entity_type' => $entityType,
                    'related_entity_id' => $entityId,
                    'type' => $taskType,
                    'reason' => "Follow-up to: {$titleDesc}",
                    'priority' => $priority,
                    'due_date' => $nextDue,
                    'status' => 'PENDING',
                    'next_action' => $nextAction,
                ]);

                if ($customerId) {
                    ActivityLog::create([
                        'tenant_id' => $tenantId,
                        'customer_id' => $customerId,
                        'activity_type' => 'NOTE',
                        'title' => "Next Action Scheduled: {$nextAction}",
                        'description' => 'Due on '.$nextDue->format('d M Y'),
                    ]);
                }
            }

            DB::commit();

            if ($request->wantsJson()) {
                return response()->json([
                    'success' => true,
                    'task_public_id' => $task->public_id,
                ]);
            }

            return back()->with('success', 'Action completed and next timeline step updated successfully!');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to complete task #{$task->id}: ".$e->getMessage(), [
                'exception' => $e,
            ]);
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Failed to complete task: '.$e->getMessage()], 500);
            }

            return back()->with('error', 'Failed to complete task: '.$e->getMessage());
        }
    }

    private function resolveTenantRecordId(string $modelClass, mixed $identifier, int $tenantId): mixed
    {
        if ($identifier === null || $identifier === '') {
            return null;
        }

        $raw = trim((string) $identifier);
        if (preg_match('/^[a-f0-9]{32}$/', $raw)) {
            $resolvedId = $modelClass::where('tenant_id', $tenantId)
                ->where('public_id', $raw)
                ->value('id');

            return $resolvedId !== null ? (int) $resolvedId : -1;
        }

        return $identifier;
    }
}
