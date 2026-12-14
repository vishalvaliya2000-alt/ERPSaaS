<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\SalesOrder;
use App\Models\Sample;
use App\Services\DashboardAnalyticsService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TaskController extends Controller
{
    public function index(Request $request)
    {
        $this->requireTenantContext();

        $status = strtoupper((string) $request->query('status', 'PENDING'));
        if (! in_array($status, ['PENDING', 'COMPLETED', 'SNOOZED', 'ALL'], true)) {
            $status = 'PENDING';
        }

        $priority = strtoupper((string) $request->query('priority', 'ALL'));
        if (! in_array($priority, ['ALL', 'URGENT', 'HIGH', 'MEDIUM', 'LOW'], true)) {
            $priority = 'ALL';
        }

        $search = trim((string) $request->query('q', ''));

        $query = FollowupTask::with(['customer', 'lead'])->orderBy('due_date');

        if ($status === 'SNOOZED') {
            $query->where('status', 'PENDING')
                ->whereNotNull('snooze_until')
                ->where('snooze_until', '>', Carbon::now());
        } elseif ($status !== 'ALL') {
            $query->where('status', $status);
        }

        if ($priority !== 'ALL') {
            $query->where('priority', $priority);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('reason', 'like', "%{$search}%")
                    ->orWhere('next_action', 'like', "%{$search}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('company_name', 'like', "%{$search}%"))
                    ->orWhereHas('lead', fn ($l) => $l->where('company_name', 'like', "%{$search}%"));
            });
        }

        $tasks = $query->paginate(25)->withQueryString();

        return view('tasks.index', compact('tasks', 'status', 'priority', 'search'));
    }

    public function store(Request $request)
    {
        $tenantId = $this->authorizeEffectiveRoles(['SALES', 'DISPATCH', 'ACCOUNTS'], 'Unauthorized: Viewers cannot create follow-up tasks.');

        $validated = $request->validate([
            'customer_name' => 'nullable|string',
            'customer_id' => ['nullable', 'integer', $this->tenantExists('customers', 'id', $tenantId)],
            'lead_id' => ['nullable', 'integer', $this->tenantExists('leads', 'id', $tenantId)],
            'reason' => 'required|string|max:1000',
            'next_action' => 'required|string|max:500',
            'priority' => 'nullable|in:URGENT,HIGH,MEDIUM,LOW',
            'due_date' => 'required|date',
            'type' => 'nullable|string|max:60',
        ]);

        DB::beginTransaction();
        try {
            $custId = $validated['customer_id'] ?? null;
            if (! $custId && ! empty($validated['customer_name'])) {
                $found = Customer::where('company_name', 'like', "%{$validated['customer_name']}%")->first();
                if ($found) {
                    $custId = $found->id;
                }
            }

            $task = FollowupTask::create([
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
                    'customer_id' => $custId,
                    'activity_type' => 'NOTE',
                    'title' => "Task Scheduled: {$task->next_action}",
                    'description' => "Reason: {$task->reason} | Due: ".$task->due_date->format('d M Y'),
                ]);
            }

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'task' => $task]);
            }

            return back()->with('success', 'Follow-up task scheduled successfully!');
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            abort(404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Failed to create task: '.$e->getMessage(), $this->safeRequestLogContext($request));
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $this->safeExceptionMessage($e, 'Failed to schedule task')], 500);
            }

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to schedule task'));
        }
    }

    public function update(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles(['SALES', 'DISPATCH', 'ACCOUNTS'], 'Unauthorized: Viewers cannot update follow-up tasks.');

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
            'next_action' => 'required|string|max:500',
            'priority' => 'required|in:URGENT,HIGH,MEDIUM,LOW',
            'due_date' => 'required|date',
        ]);

        try {
            $task = FollowupTask::where('tenant_id', $tenantId)->findOrFail($id);
            $this->assertSameTenant($task, $tenantId);

            $task->update([
                'reason' => $validated['reason'],
                'next_action' => $validated['next_action'],
                'priority' => $validated['priority'],
                'due_date' => Carbon::parse($validated['due_date']),
            ]);

            DashboardAnalyticsService::forgetTenantCache($tenantId);

            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'task' => $task->fresh()]);
            }

            return back()->with('success', 'Follow-up task updated successfully.');
        } catch (ModelNotFoundException $e) {
            abort(404);
        } catch (\Throwable $e) {
            Log::error("Failed to update task #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->withInput()->with('error', $this->safeExceptionMessage($e, 'Failed to update task'));
        }
    }

    public function snooze(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles(['SALES', 'DISPATCH', 'ACCOUNTS'], 'Unauthorized: Viewers cannot snooze follow-up tasks.');

        $validated = $request->validate([
            'snooze_days' => 'nullable|integer|min:1|max:90',
            'snooze_until' => 'nullable|date|after_or_equal:today',
        ]);

        DB::beginTransaction();
        try {
            $task = FollowupTask::where('tenant_id', $tenantId)->findOrFail($id);
            $this->assertSameTenant($task, $tenantId);

            $targetDate = ! empty($validated['snooze_until'])
                ? Carbon::parse($validated['snooze_until'])->startOfDay()->setHour(9)
                : Carbon::now()->addDays((int) ($validated['snooze_days'] ?? 3))->startOfDay()->setHour(9);

            $task->update([
                'status' => 'PENDING',
                'snooze_until' => $targetDate,
                'due_date' => $targetDate,
            ]);

            if ($task->customer_id) {
                ActivityLog::create([
                    'customer_id' => $task->customer_id,
                    'activity_type' => 'NOTE',
                    'title' => "Task Snoozed: {$task->next_action}",
                    'description' => 'Rescheduled until '.$targetDate->format('d M Y'),
                ]);
            }

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'task' => $task->fresh()]);
            }

            return back()->with('success', 'Task snoozed until '.$targetDate->format('d M Y').'.');
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            abort(404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to snooze task #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to snooze task'));
        }
    }

    public function destroy(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles(['SALES', 'DISPATCH', 'ACCOUNTS'], 'Unauthorized: Viewers cannot delete follow-up tasks.');

        try {
            $task = FollowupTask::where('tenant_id', $tenantId)->findOrFail($id);
            $this->assertSameTenant($task, $tenantId);

            $task->delete();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            if ($request->wantsJson()) {
                return response()->json(['success' => true]);
            }

            return back()->with('success', 'Follow-up task deleted.');
        } catch (ModelNotFoundException $e) {
            abort(404);
        } catch (\Throwable $e) {
            Log::error("Failed to delete task #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to delete task'));
        }
    }

    public function complete(Request $request, $id)
    {
        $tenantId = $this->authorizeEffectiveRoles(['SALES', 'DISPATCH', 'ACCOUNTS'], 'Unauthorized: Viewers cannot complete follow-up tasks.');

        $validated = $request->validate([
            'outcome_notes' => 'nullable|string',
            'needs_next_action' => 'nullable|boolean',
            'next_action' => 'nullable|string|max:500',
            'next_due_date' => 'nullable|date',
            'priority' => 'nullable|in:URGENT,HIGH,MEDIUM,LOW',
        ]);

        $outcome = $validated['outcome_notes'] ?? 'Action completed';
        $needsNext = $request->boolean('needs_next_action', true);
        $nextAction = $validated['next_action'] ?? null;
        $nextDueDate = $validated['next_due_date'] ?? null;
        $priority = $validated['priority'] ?? 'HIGH';
        $nextDue = $nextDueDate ? Carbon::parse($nextDueDate) : Carbon::now()->addDays(3);

        $customerId = null;
        $leadId = null;
        $taskType = 'SALES_FOLLOWUP';
        $entityType = null;
        $entityId = null;
        $titleDesc = 'Follow-up Action Completed';

        DB::beginTransaction();
        try {
            if (is_string($id) && str_starts_with($id, 'inv-')) {
                $invId = (int) substr($id, 4);
                $inv = Invoice::with('customer')->where('tenant_id', $tenantId)->findOrFail($invId);
                $this->assertSameTenant($inv, $tenantId);
                $customerId = $inv->customer_id;
                $taskType = 'PAYMENT_FOLLOWUP';
                $entityType = 'INVOICE';
                $entityId = $inv->id;
                $titleDesc = "Payment follow-up for Invoice {$inv->invoice_number}";

                // Mark any pending tasks for this invoice as completed
                FollowupTask::where('tenant_id', $tenantId)
                    ->where('related_entity_type', 'INVOICE')
                    ->where('related_entity_id', $inv->id)
                    ->where('status', 'PENDING')
                    ->update([
                        'status' => 'COMPLETED',
                        'outcome_notes' => $outcome,
                        'completed_at' => Carbon::now(),
                    ]);
            } elseif (is_string($id) && str_starts_with($id, 'lead-')) {
                $lId = (int) substr($id, 5);
                $lead = Lead::where('tenant_id', $tenantId)->findOrFail($lId);
                $this->assertSameTenant($lead, $tenantId);
                $leadId = $lead->id;
                $taskType = 'LEAD_NURTURING';
                $entityType = 'LEAD';
                $entityId = $lead->id;
                $titleDesc = "Prospect follow-up for {$lead->company_name}";

                FollowupTask::where('tenant_id', $tenantId)
                    ->where('lead_id', $lead->id)
                    ->where('status', 'PENDING')
                    ->update([
                        'status' => 'COMPLETED',
                        'outcome_notes' => $outcome,
                        'completed_at' => Carbon::now(),
                    ]);
            } elseif (is_string($id) && str_starts_with($id, 'sample-')) {
                $sId = (int) substr($id, 7);
                $sample = Sample::with('customer')->where('tenant_id', $tenantId)->findOrFail($sId);
                $this->assertSameTenant($sample, $tenantId);
                $customerId = $sample->customer_id;
                $taskType = 'SAMPLE_TRIAL';
                $entityType = 'SAMPLE';
                $entityId = $sample->id;
                $titleDesc = 'Sample evaluation follow-up';

                FollowupTask::where('tenant_id', $tenantId)
                    ->where('related_entity_type', 'SAMPLE')
                    ->where('related_entity_id', $sample->id)
                    ->where('status', 'PENDING')
                    ->update([
                        'status' => 'COMPLETED',
                        'outcome_notes' => $outcome,
                        'completed_at' => Carbon::now(),
                    ]);
            } else {
                $cleanId = is_string($id) && str_starts_with($id, 'task-') ? (int) substr($id, 5) : (int) $id;
                $task = FollowupTask::with(['customer', 'lead'])->where('tenant_id', $tenantId)->findOrFail($cleanId);
                $this->assertSameTenant($task, $tenantId);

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

                // If this is a Sales Order task and outcome remarks indicate client will update / dispatch as per requirement,
                // update the Sales Order notes so subsequent daily crons won't recreate the same follow-up!
                if ($task->related_entity_type === 'SALES_ORDER' && $task->related_entity_id) {
                    $so = SalesOrder::where('tenant_id', $tenantId)->find($task->related_entity_id);
                    if ($so) {
                        $existingNotes = $so->notes ? ($so->notes.' | ') : '';
                        $so->update(['notes' => $existingNotes.$outcome]);
                    }
                }
            }

            // Log Activity Note on Customer Timeline
            if ($customerId) {
                ActivityLog::create([
                    'customer_id' => $customerId,
                    'activity_type' => 'NOTE',
                    'title' => "Completed: {$titleDesc}",
                    'description' => "Outcome: {$outcome}",
                ]);
            }

            // Schedule Next Follow-up Task if requested
            if ($needsNext && $nextAction) {
                FollowupTask::create([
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
                        'customer_id' => $customerId,
                        'activity_type' => 'NOTE',
                        'title' => "Next Action Scheduled: {$nextAction}",
                        'description' => 'Due on '.$nextDue->format('d M Y'),
                    ]);
                }
            }

            DB::commit();
            DashboardAnalyticsService::forgetTenantCache($tenantId);

            if ($request->wantsJson()) {
                return response()->json(['success' => true]);
            }

            return back()->with('success', 'Action completed and next timeline step updated successfully!');
        } catch (ModelNotFoundException $e) {
            DB::rollBack();
            abort(404);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Failed to complete task #{$id}: ".$e->getMessage(), $this->safeRequestLogContext($request));
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => $this->safeExceptionMessage($e, 'Failed to complete task')], 500);
            }

            return back()->with('error', $this->safeExceptionMessage($e, 'Failed to complete task'));
        }
    }
}
