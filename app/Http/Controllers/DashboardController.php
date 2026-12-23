<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CommercialShipmentItem;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\PaymentReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use App\Services\DashboardAnalyticsService;
use App\Services\TenantManager;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        $tenantId = TenantManager::getTenantId();
        $user = auth()->user();
        $userName = $user?->first_name ?: ($user?->name ?: 'Vishal');

        // 1. FINANCIAL EXECUTIVE PULSE (Single SQL aggregate query — zero Invoice model hydration)
        $cdnAgg = DB::table('credit_debit_notes')
            ->where('tenant_id', $tenantId)
            ->where('status', '!=', 'CANCELLED')
            ->selectRaw("
                invoice_id,
                COALESCE(SUM(CASE WHEN note_type IN ('CREDIT_NOTE', 'CREDIT') THEN total_amount ELSE 0 END), 0) as credits,
                COALESCE(SUM(CASE WHEN note_type IN ('DEBIT_NOTE', 'DEBIT') THEN total_amount ELSE 0 END), 0) as debits
            ")
            ->groupBy('invoice_id');

        $adjTotalExpr = 'CASE WHEN (inv.total_amount + COALESCE(cdn.debits, 0) - COALESCE(cdn.credits, 0)) > 0 THEN (inv.total_amount + COALESCE(cdn.debits, 0) - COALESCE(cdn.credits, 0)) ELSE 0 END';
        $adjBalExpr = "CASE WHEN (({$adjTotalExpr}) - COALESCE(inv.amount_received, 0)) > 0 THEN (({$adjTotalExpr}) - COALESCE(inv.amount_received, 0)) ELSE 0 END";

        $invoicePulse = DB::table('invoices as inv')
            ->leftJoinSub($cdnAgg, 'cdn', fn ($join) => $join->on('cdn.invoice_id', '=', 'inv.id'))
            ->where('inv.tenant_id', $tenantId)
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(inv.total_amount), 0) as total_sales,
                COALESCE(SUM({$adjBalExpr}), 0) as outstanding_receivables,
                COALESCE(SUM(CASE WHEN ({$adjBalExpr}) <= 0 AND (COALESCE(inv.amount_received, 0) > 0 OR COALESCE(cdn.credits, 0) > 0 OR inv.status = 'PAID') THEN 1 ELSE 0 END), 0) as paid_count,
                COALESCE(SUM(CASE WHEN ({$adjBalExpr}) > 0 THEN 1 ELSE 0 END), 0) as pending_count
            ")
            ->first();

        $totalInvoicesCount = (int) ($invoicePulse->total_count ?? 0);
        $totalSales = round((float) ($invoicePulse->total_sales ?? 0), 2);
        $outstandingReceivables = round((float) ($invoicePulse->outstanding_receivables ?? 0), 2);
        $paidInvoicesCount = (int) ($invoicePulse->paid_count ?? 0);
        $pendingInvoicesCount = (int) ($invoicePulse->pending_count ?? 0);

        $totalCollected = (float) PaymentReceipt::where('tenant_id', $tenantId)->where('payment_mode', '!=', 'ADVANCE_OFFSET')->sum('amount_received');
        $totalExpenses = (float) PurchaseOrder::where('tenant_id', $tenantId)->sum('total_amount');
        $collectionRate = $totalSales > 0 ? round(($totalCollected / $totalSales) * 100, 1) : 0;

        // 2. FACTORY & FULFILLMENT VELOCITY (Consolidated into 1 aggregate query)
        $soStats = DB::table('sales_order_items')
            ->where('tenant_id', $tenantId)
            ->selectRaw("
                COALESCE(SUM(order_qty), 0) as total_ordered,
                COALESCE(SUM(CASE WHEN status IN ('PENDING', 'PARTIAL') THEN balance_qty ELSE 0 END), 0) as pending_qty,
                COUNT(CASE WHEN status IN ('PENDING', 'PARTIAL') THEN 1 END) as open_lines
            ")
            ->first();

        $totalOrderedQty = (float) ($soStats->total_ordered ?? 0);
        $pendingShipmentQty = (float) ($soStats->pending_qty ?? 0);
        $openOrderLines = (int) ($soStats->open_lines ?? 0);
        $totalDispatchedQty = (float) CommercialShipmentItem::where('tenant_id', $tenantId)->sum('quantity');
        $fulfillmentRate = $totalOrderedQty > 0 ? round(($totalDispatchedQty / $totalOrderedQty) * 100, 1) : 0;

        // 3. PRODUCT-WISE DISPATCH PROGRESS (Live Factory Radar - Strict Tenant Isolated)
        $productDispatches = SalesOrderItem::with('product')
            ->where('tenant_id', $tenantId)
            ->select(
                'product_id',
                DB::raw('SUM(order_qty) as total_ordered'),
                DB::raw('SUM(shipped_qty) as total_shipped'),
                DB::raw('SUM(balance_qty) as total_balance')
            )
            ->groupBy('product_id')
            ->get()
            ->map(function ($item) {
                $ordered = (float) $item->total_ordered;
                $shipped = (float) $item->total_shipped;
                $balance = (float) $item->total_balance;
                $pct = $ordered > 0 ? round(($shipped / $ordered) * 100, 1) : 0;

                return [
                    'product_name' => $item->product?->product_name ?? 'Dehydrated Product',
                    'ordered_qty' => $ordered,
                    'shipped_qty' => $shipped,
                    'balance_qty' => $balance,
                    'progress_pct' => $pct,
                ];
            });

        // 4. PIPELINE & LEADS
        $leadsStats = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->whereNotIn('stage', ['WON', 'LOST'])
            ->selectRaw('COUNT(*) as active_count, COALESCE(SUM(estimated_value), 0) as pipeline_value')
            ->first();
        $leadsPipelineValue = (float) ($leadsStats->pipeline_value ?? 0);
        $activeLeadsCount = (int) ($leadsStats->active_count ?? 0);
        $samplesInTrialCount = Sample::where('tenant_id', $tenantId)->whereIn('trial_status', ['Pending', 'Pending Evaluation', 'In Trial'])->count();

        // 5. TRACK SNOOZED / COMPLETED ACTIONS FOR INBOX ZERO LOGIC
        $seenEntityKeys = [];
        $futureTaskEntityKeys = [];
        $completedTodayEntityKeys = [];

        $futureTasks = FollowupTask::where('tenant_id', $tenantId)
            ->where('status', 'PENDING')
            ->whereDate('due_date', '>', Carbon::today())
            ->get(['id', 'related_entity_type', 'related_entity_id']);

        foreach ($futureTasks as $ft) {
            if ($ft->related_entity_type && $ft->related_entity_id) {
                $eType = strtolower($ft->related_entity_type);
                $futureTaskEntityKeys[$eType.'-'.$ft->related_entity_id] = true;
                if ($eType === 'invoice') {
                    $futureTaskEntityKeys['inv-'.$ft->related_entity_id] = true;
                }
            }
        }

        $completedTodayTasks = FollowupTask::where('tenant_id', $tenantId)
            ->where('status', 'COMPLETED')
            ->whereDate('completed_at', Carbon::today())
            ->get(['id', 'related_entity_type', 'related_entity_id']);

        foreach ($completedTodayTasks as $ct) {
            if ($ct->related_entity_type && $ct->related_entity_id) {
                $eType = strtolower($ct->related_entity_type);
                $completedTodayEntityKeys[$eType.'-'.$ct->related_entity_id] = true;
                if ($eType === 'invoice') {
                    $completedTodayEntityKeys['inv-'.$ct->related_entity_id] = true;
                }
            }
            $completedTodayEntityKeys['task-'.$ct->id] = true;
        }

        // 6. HIGH-IMPACT DECISION QUEUE (Unified & Strictly Deduplicated)
        $decisionQueue = collect();

        // Active Tasks from FollowupTask table
        $activeTasks = FollowupTask::with(['customer', 'lead'])
            ->where('tenant_id', $tenantId)
            ->where('status', 'PENDING')
            ->whereDate('due_date', '<=', Carbon::today()->addDays(1))
            ->orderByRaw("CASE WHEN priority = 'URGENT' THEN 1 WHEN priority = 'HIGH' THEN 2 WHEN priority = 'MEDIUM' THEN 3 ELSE 4 END")
            ->orderBy('due_date')
            ->get();

        // Targeted lookup only for invoice numbers referenced by PAYMENT_FOLLOWUP tasks
        $referencedInvoiceNumbers = [];
        foreach ($activeTasks as $t) {
            if ($t->type === 'PAYMENT_FOLLOWUP' && preg_match('/(INV-[0-9]+|BOS[0-9]+)/i', $t->reason.' '.$t->pending_item, $invMatch)) {
                $referencedInvoiceNumbers[] = $invMatch[0];
            }
        }
        $tenantInvoicesKeyed = ! empty($referencedInvoiceNumbers)
            ? Invoice::where('tenant_id', $tenantId)->whereIn('invoice_number', array_unique($referencedInvoiceNumbers))->get()->keyBy('invoice_number')
            : collect();

        foreach ($activeTasks as $t) {
            // Check if this task is for an on-demand order that should be skipped (e.g. PO-132)
            $reasonLower = strtolower($t->reason.' '.$t->pending_item);
            if (str_contains($reasonLower, 'po-132') || str_contains($reasonLower, 'on-demand') || str_contains($reasonLower, 'on demand')) {
                // Delete stale task from database
                $t->delete();

                continue;
            }

            // Auto-resolve tasks if the underlying invoice is already paid
            if ($t->type === 'PAYMENT_FOLLOWUP') {
                if (preg_match('/(INV-[0-9]+|BOS[0-9]+)/i', $t->reason.' '.$t->pending_item, $invMatch)) {
                    $inv = $tenantInvoicesKeyed->get($invMatch[0]);
                    if ($inv && ($inv->balance_due <= 0 || $inv->status === 'PAID')) {
                        $t->update(['status' => 'COMPLETED', 'completed_at' => Carbon::now()]);

                        continue;
                    }
                }
            }

            // Auto-resolve if sales order is already completed
            if ($t->type === 'SALES_FOLLOWUP') {
                if (preg_match('/(PO[- ][0-9a-z\/]+)/i', $t->reason.' '.$t->pending_item, $poMatch)) {
                    $cleanPo = trim($poMatch[0]);
                    $so = SalesOrder::where('tenant_id', $tenantId)->where(function ($q) use ($cleanPo) {
                        $q->where('order_number', $cleanPo)->orWhere('po_number', $cleanPo);
                    })->first();
                    if ($so && ($so->status === 'COMPLETED' || $so->isFullyDelivered())) {
                        $t->update(['status' => 'COMPLETED', 'completed_at' => Carbon::now()]);

                        continue;
                    }
                }
            }

            // Auto-resolve if shipment is already delivered
            if ($t->type === 'DELIVERY_CONFIRMATION') {
                if (preg_match('/LR\s*([0-9]+)/i', $t->reason.' '.$t->pending_item, $lrMatch)) {
                    $shp = CommercialShipment::where('tenant_id', $tenantId)->where('lr_number', $lrMatch[1])->first();
                    if ($shp && $shp->status === 'DELIVERED') {
                        $t->update(['status' => 'COMPLETED', 'completed_at' => Carbon::now()]);

                        continue;
                    }
                }
            }

            $entityType = $t->related_entity_type ? strtolower($t->related_entity_type) : 'task';
            $entityId = $t->related_entity_id ?: $t->id;
            $key = "{$entityType}-{$entityId}";

            if (isset($seenEntityKeys[$key])) {
                continue;
            }
            $seenEntityKeys[$key] = true;
            if ($entityType === 'invoice') {
                $seenEntityKeys['inv-'.$entityId] = true;
            }

            $rel = formatRelativeDate($t->due_date);
            $compName = $t->customer?->company_name ?? $t->lead?->company_name ?? 'Priority Follow-up';
            $contact = $t->customer?->primary_contact_person ?? $t->lead?->contact_person ?? 'Sir';
            $phone = $t->customer?->primary_phone ?? $t->lead?->phone ?? '';

            $badgeColor = match ($t->priority) {
                'URGENT' => 'rose',
                'HIGH' => 'amber',
                'MEDIUM' => 'blue',
                default => 'slate',
            };

            $decisionQueue->push([
                'id' => $key,
                'task_id' => $t->public_id ?? $t->id,
                'complete_url' => route('tasks.complete', $t),
                'type' => 'TASK',
                'badge' => str_replace('_', ' ', $t->type),
                'badge_color' => $badgeColor,
                'customer_name' => $compName,
                'contact_person' => $contact,
                'phone' => $phone,
                'title' => $t->reason,
                'next_action' => $t->next_action,
                'amount' => null,
                'due_date_text' => $rel['text'],
                'is_overdue' => $rel['isOverdue'],
                'suggested_message' => "Hi {$contact}, following up regarding {$t->reason}. Please let me know how you would like to proceed.",
            ]);
        }

        // 7. ACTIVE CONSIGNMENTS IN-TRANSIT (Transporter Feed)
        $activeShipments = CommercialShipment::with([
            'salesOrder.customer',
            'items.salesOrderItem.product',
            'items.salesOrderItem.salesOrder.customer',
            'lrDocument',
        ])
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['DISPATCHED', 'IN_TRANSIT'])
            ->orderByDesc('shipment_date')
            ->take(6)
            ->get()
            ->map(function ($shp) {
                $firstItem = $shp->items->first();
                $prodName = $firstItem ? ($firstItem->salesOrderItem?->product?->product_name ?? 'Dehydrated goods') : 'Dehydrated goods';
                $qty = $shp->items->sum('quantity');
                $cust = $shp->salesOrder?->customer ?? $shp->items->first()?->salesOrderItem?->salesOrder?->customer;
                $contactName = $cust?->primary_contact_person ?: ($cust?->company_name ?: 'there');

                return [
                    'id' => 'shipment-'.($shp->public_id ?? $shp->id),
                    'shipment_id' => $shp->public_id ?? $shp->id,
                    'status_url' => route('shipments.status', $shp),
                    'lr_url' => $shp->lr_url,
                    'title' => "LR {$shp->lr_number} · {$shp->customer_names}",
                    'transporter' => $shp->transporter ?: 'Direct Dispatch',
                    'lr_number' => $shp->lr_number,
                    'destination' => $shp->destination ?: ($cust?->city ?? 'Destination Godown'),
                    'status' => $shp->status ?: 'IN_TRANSIT',
                    'qty_text' => number_format($qty)." KG ({$prodName})",
                    'po_numbers' => $shp->po_numbers,
                    'date' => $shp->shipment_date->format('d M Y'),
                    'contact_person' => $contactName,
                    'phone' => $cust?->primary_phone ?? '',
                    'suggested_message' => "Hi {$contactName}, dispatch update: your consignment under LR {$shp->lr_number} ({$shp->transporter}) is currently in transit to {$shp->destination}. Expected delivery shortly.",
                ];
            });

        // 8. KEY ACCOUNTS SUMMARY (Unused in view, keep lightweight collection)
        $keyAccounts = collect();

        // 9. DAILY EXECUTION PROGRESS
        $completedTodayCount = $completedTodayTasks->count();
        $pendingDecisionCount = $decisionQueue->count();
        $totalDailyActions = $pendingDecisionCount + $completedTodayCount;
        $dailyProgressPct = ($totalDailyActions > 0) ? round(($completedTodayCount / $totalDailyActions) * 100) : 100;

        // 10. AI EXECUTIVE REAL-TIME BRIEFING
        $hour = Carbon::now()->hour;
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

        $summaryParts = [];
        if ($outstandingReceivables > 0) {
            $summaryParts[] = 'You have '.formatINR($outstandingReceivables).' in outstanding receivables ('.$collectionRate.'% collected to date)';
        } elseif ($totalSales > 0) {
            $summaryParts[] = 'All issued invoices are 100% collected ('.formatINR($totalCollected).')';
        }

        if ($pendingShipmentQty > 0) {
            $summaryParts[] = number_format($pendingShipmentQty)." KG pending dispatch across {$openOrderLines} open sales order line(s)";
        }

        $activeShipmentsCount = $activeShipments->count();
        if ($activeShipmentsCount > 0) {
            $summaryParts[] = "{$activeShipmentsCount} consignment(s) currently in transit";
        }

        if (empty($summaryParts)) {
            $summary = 'Welcome to your ERP Command Center. Your workspace is active with 0 pending bottlenecks. Add your first customer or sales order to begin tracking operations.';
        } else {
            $summary = implode(' and ', $summaryParts).'.';
        }

        $aiBriefing = [
            'greeting' => $greeting,
            'summary' => $summary,
            'focus_items_count' => $pendingDecisionCount,
        ];

        // 11. DOCUMENT INTELLIGENCE & DOCUMENTS REQUIRING ATTENTION
        $now = Carbon::now();
        $thisMonthStart = $now->copy()->startOfMonth();
        $thisMonthEnd = $now->copy()->endOfMonth();
        $today = Carbon::today();

        // Metric 1: POs this month
        $posStats = BusinessDocument::where('tenant_id', $tenantId)
            ->where('document_type', 'PO')
            ->where(function ($q) use ($thisMonthStart, $thisMonthEnd) {
                $q->whereBetween('document_date', [$thisMonthStart, $thisMonthEnd])
                    ->orWhereBetween('created_at', [$thisMonthStart, $thisMonthEnd]);
            })
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(total_amount), 0) as total_value')
            ->first();

        $posThisMonthCount = (int) ($posStats->total_count ?? 0);
        $posThisMonthValue = (float) ($posStats->total_value ?? 0);

        if ($posThisMonthCount === 0) {
            $soStats = SalesOrder::where('tenant_id', $tenantId)
                ->whereBetween('created_at', [$thisMonthStart, $thisMonthEnd])
                ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(total_amount), 0) as total_value')
                ->first();
            $posThisMonthCount = (int) ($soStats->total_count ?? 0);
            $posThisMonthValue = (float) ($soStats->total_value ?? 0);
        }

        // Metric 2: Invoices this month
        $invStats = Invoice::where('tenant_id', $tenantId)
            ->where(function ($q) use ($thisMonthStart, $thisMonthEnd) {
                $q->whereBetween('invoice_date', [$thisMonthStart, $thisMonthEnd])
                    ->orWhereBetween('created_at', [$thisMonthStart, $thisMonthEnd]);
            })
            ->selectRaw('COUNT(*) as total_count, COALESCE(SUM(total_amount), 0) as total_value')
            ->first();

        $invoicesThisMonthCount = (int) ($invStats->total_count ?? 0);
        $invoicesThisMonthValue = (float) ($invStats->total_value ?? 0);

        // Total documents breakdown (totalInvoicesCount reused from $invoicePulse above)
        $totalPOsCount = BusinessDocument::where('tenant_id', $tenantId)->where('document_type', 'PO')->count();
        if ($totalPOsCount === 0) {
            $totalPOsCount = SalesOrder::where('tenant_id', $tenantId)->count();
        }
        $totalLRsCount = CommercialShipment::where('tenant_id', $tenantId)->count();

        // Dispatched but not invoiced (count + top 3 without hydrating all rows)
        $dispatchedNotInvoicedQuery = CommercialShipment::where('tenant_id', $tenantId)
            ->whereDoesntHave('invoices');
        $dispatchedNotInvoicedCount = (clone $dispatchedNotInvoicedQuery)->count();
        $dispatchedNotInvoiced = $dispatchedNotInvoicedQuery
            ->with(['salesOrder.customer'])
            ->take(3)
            ->get();

        // Delivered but payment pending (single SQL aggregate reusing $cdnAgg — zero model hydration)
        $deliveredPendingPaymentCount = (int) DB::table('commercial_shipments as cs')
            ->where('cs.tenant_id', $tenantId)
            ->where('cs.status', 'DELIVERED')
            ->whereExists(function ($q) use ($tenantId, $cdnAgg, $adjBalExpr) {
                $q->select(DB::raw(1))
                    ->from('invoices as inv')
                    ->leftJoinSub($cdnAgg, 'cdn', fn ($join) => $join->on('cdn.invoice_id', '=', 'inv.id'))
                    ->whereColumn('inv.commercial_shipment_id', 'cs.id')
                    ->where('inv.tenant_id', $tenantId)
                    ->whereRaw("({$adjBalExpr}) > 0");
            })
            ->count();

        // Overdue & Due-Within-7-Days invoices (single query, partitioned in PHP)
        $dueCutoff = $today->copy()->addDays(7);
        $attentionInvoices = Invoice::where('tenant_id', $tenantId)
            ->where(function ($q) use ($dueCutoff) {
                $q->where('status', 'OVERDUE')
                    ->orWhere('due_date', '<=', $dueCutoff);
            })
            ->where(function ($q) {
                $q->where('status', '!=', 'PAID')
                    ->orWhere('balance_due', '>', 0);
            })
            ->with(['customer', 'salesOrder', 'creditDebitNotes'])
            ->orderBy('due_date', 'asc')
            ->get()
            ->filter(fn ($i) => ! $i->is_settled && $i->adjusted_balance_due > 0);

        $overdueInvoices = $attentionInvoices->filter(
            fn ($i) => $i->status === 'OVERDUE' || ($i->due_date && $i->due_date->lt($today))
        );
        $overdueInvoicesCount = $overdueInvoices->count();

        $dueSoonInvoices = $attentionInvoices->filter(
            fn ($i) => $i->due_date && $i->due_date->gte($today) && $i->due_date->lte($dueCutoff)
        );

        // Open POs with no dispatches/shipments
        $unshippedOrders = SalesOrder::where('tenant_id', $tenantId)
            ->whereIn('status', ['PENDING', 'CONFIRMED', 'PROCESSING'])
            ->whereDoesntHave('shipments')
            ->with(['customer'])
            ->latest()
            ->take(5)
            ->get();

        $unshippedOrdersCount = $unshippedOrders->count() < 5
            ? $unshippedOrders->count()
            : SalesOrder::where('tenant_id', $tenantId)
                ->whereIn('status', ['PENDING', 'CONFIRMED', 'PROCESSING'])
                ->whereDoesntHave('shipments')
                ->count();

        $documentMetrics = [
            'pos_this_month_count' => $posThisMonthCount,
            'pos_this_month_value' => $posThisMonthValue,
            'invoices_this_month_count' => $invoicesThisMonthCount,
            'invoices_this_month_value' => $invoicesThisMonthValue,
            'total_pos' => $totalPOsCount,
            'total_invoices' => $totalInvoicesCount,
            'total_lrs' => $totalLRsCount,
            'pending_payment_count' => $pendingInvoicesCount,
            'overdue_count' => $overdueInvoicesCount,
            'dispatched_not_invoiced_count' => $dispatchedNotInvoicedCount,
            'delivered_pending_payment_count' => $deliveredPendingPaymentCount,
            'unshipped_pos_count' => $unshippedOrdersCount,
        ];

        // Build prioritized Documents Requiring Attention collection
        $documentsAttention = collect();

        // 1. Overdue Invoices (High Severity - Red)
        foreach ($overdueInvoices->take(4) as $inv) {
            $daysOverdue = $inv->due_date ? max(1, (int) $inv->due_date->diffInDays($today)) : 0;
            $documentsAttention->push([
                'type' => 'INVOICE',
                'severity' => 'red',
                'badge' => "{$daysOverdue}d Overdue",
                'title' => "Invoice #{$inv->invoice_number}",
                'subtitle' => $inv->customer?->company_name ?: 'Unknown Customer',
                'amount' => $inv->adjusted_balance_due,
                'description' => 'Balance ₹'.number_format($inv->adjusted_balance_due).' pending since '.($inv->due_date ? $inv->due_date->format('d M Y') : 'N/A'),
                'action_label' => 'Collect / View',
                'action_url' => route('invoices.index').'?search='.urlencode($inv->invoice_number),
                'doc_url' => route('invoices.index').'?search='.urlencode($inv->invoice_number),
            ]);
        }

        // 2. Dispatches with No Invoice (Warning Severity - Amber)
        foreach ($dispatchedNotInvoiced->take(3) as $shp) {
            $documentsAttention->push([
                'type' => 'SHIPMENT_UNINVOICED',
                'severity' => 'amber',
                'badge' => 'Uninvoiced Dispatch',
                'title' => "Shipment #{$shp->shipment_number}".($shp->lr_number ? " (LR: {$shp->lr_number})" : ''),
                'subtitle' => $shp->salesOrder?->customer?->company_name ?: ($shp->transporter ?: 'Direct Dispatch'),
                'amount' => null,
                'description' => 'Dispatched on '.($shp->shipment_date ? $shp->shipment_date->format('d M Y') : 'N/A').' — Tax Invoice not generated yet',
                'action_label' => 'Generate Invoice',
                'action_url' => route('invoices.index'),
                'doc_url' => route('shipments.index').'?search='.urlencode($shp->shipment_number),
            ]);
        }

        // 3. Open POs with no shipments (Information - Blue)
        foreach ($unshippedOrders->take(3) as $ord) {
            $daysSinceOrder = $ord->created_at ? (int) $ord->created_at->diffInDays($today) : 0;
            $documentsAttention->push([
                'type' => 'PO_UNSHIPPED',
                'severity' => 'blue',
                'badge' => 'Unshipped PO',
                'title' => "PO #{$ord->order_number}",
                'subtitle' => $ord->customer?->company_name ?: 'Direct Customer',
                'amount' => $ord->total_amount,
                'description' => '₹'.number_format($ord->total_amount)." confirmed {$daysSinceOrder}d ago — awaiting factory consignment/LR",
                'action_label' => 'Create Dispatch',
                'action_url' => route('shipments.index'),
                'doc_url' => route('orders.index').'?search='.urlencode($ord->order_number),
            ]);
        }

        // 4. Invoices Due Within 7 Days (Yellow)
        foreach ($dueSoonInvoices->take(3) as $inv) {
            $daysLeft = $inv->due_date ? max(0, (int) $today->diffInDays($inv->due_date)) : 0;
            $documentsAttention->push([
                'type' => 'INVOICE_DUE_SOON',
                'severity' => 'yellow',
                'badge' => "Due in {$daysLeft}d",
                'title' => "Invoice #{$inv->invoice_number}",
                'subtitle' => $inv->customer?->company_name ?: 'Customer',
                'amount' => $inv->adjusted_balance_due,
                'description' => '₹'.number_format($inv->adjusted_balance_due).' due on '.($inv->due_date ? $inv->due_date->format('d M Y') : 'N/A'),
                'action_label' => 'Send Reminder',
                'action_url' => route('invoices.index').'?search='.urlencode($inv->invoice_number),
                'doc_url' => route('invoices.index').'?search='.urlencode($inv->invoice_number),
            ]);
        }

        // 12. COMPREHENSIVE EXECUTIVE ANALYTICS (Cached for 60s per tenant; user KPI computed outside tenant cache)
        $analyticsService = app(DashboardAnalyticsService::class);
        $analytics = Cache::remember("dashboard_analytics_{$tenantId}", 60, function () use ($analyticsService, $tenantId) {
            return $analyticsService->getAllAnalytics($tenantId, [], false);
        });

        $userMonthlySales = ($tenantId && $user?->id)
            ? $analyticsService->getUserMonthlySalesSummary((int) $tenantId, (int) $user->id)
            : $analyticsService->emptyUserMonthlySalesSummary($tenantId);

        return view('dashboard', compact(
            'totalSales',
            'totalCollected',
            'outstandingReceivables',
            'totalExpenses',
            'collectionRate',
            'paidInvoicesCount',
            'pendingInvoicesCount',
            'totalOrderedQty',
            'totalDispatchedQty',
            'pendingShipmentQty',
            'fulfillmentRate',
            'openOrderLines',
            'productDispatches',
            'leadsPipelineValue',
            'activeLeadsCount',
            'samplesInTrialCount',
            'decisionQueue',
            'activeShipments',
            'keyAccounts',
            'completedTodayCount',
            'dailyProgressPct',
            'aiBriefing',
            'analytics',
            'userMonthlySales',
            'documentMetrics',
            'documentsAttention'
        ));
    }

    /**
     * Async Dashboard Analytics Endpoint for fast client-side reactive filtering
     */
    public function analytics(Request $request, DashboardAnalyticsService $service)
    {
        $tenantId = TenantManager::getTenantId();
        $filters = [
            'period' => $request->query('period', 'this_fy'),
            'fy' => $request->query('fy'),
            'customer_id' => $request->query('customer_id'),
            'product_id' => $request->query('product_id'),
        ];

        $data = $service->getAllAnalytics($tenantId, $filters);

        return response()->json($data);
    }

    /**
     * On-Demand Trigger: Clean previous follow-ups & scan live data for active tenant
     */
    public function generateActions(Request $request)
    {
        $tenantId = TenantManager::getTenantId();

        // Run the Artisan Command for this specific tenant
        Artisan::call('erp:generate-daily-actions', [
            '--tenant' => $tenantId,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Today's Priority Decision Queue refreshed with live scanned data!",
            ]);
        }

        return redirect()->route('dashboard')->with('success', "Today's Priority Decision Queue refreshed with live scanned data!");
    }

    /**
     * Get compiled Evening Executive Briefing for active tenant
     */
    public function dailyDigest(Request $request)
    {
        $tenantId = TenantManager::getTenantId();
        $tenant = TenantManager::getTenant();
        $today = Carbon::today();
        $tomorrow = Carbon::tomorrow();

        // 1. Dispatches
        $todayShipments = CommercialShipment::with(['salesOrder.customer', 'items.salesOrderItem.product'])
            ->where('tenant_id', $tenantId)
            ->whereDate('shipment_date', $today)
            ->get();

        $totalDispatchedKg = 0;
        $shipmentItems = [];
        foreach ($todayShipments as $shp) {
            $qty = (float) $shp->items->sum('quantity');
            $totalDispatchedKg += $qty;
            $cust = $shp->salesOrder?->customer ?? $shp->items->first()?->salesOrderItem?->salesOrder?->customer;
            $firstProd = $shp->items->first()?->salesOrderItem?->product?->product_name ?? 'Dehydrated goods';
            $shipmentItems[] = [
                'lr' => $shp->lr_number ?: $shp->shipment_number,
                'transporter' => $shp->transporter ?: 'Direct',
                'customer' => $cust?->company_name ?? 'Buyer',
                'product' => $firstProd,
                'destination' => $shp->destination ?: ($cust?->city ?? 'Godown'),
                'qty' => $qty,
            ];
        }

        // 2. Collections
        $todayReceipts = PaymentReceipt::with('customer')
            ->where('tenant_id', $tenantId)
            ->where('payment_mode', '!=', 'ADVANCE_OFFSET')
            ->whereDate('receipt_date', $today)
            ->get();

        $totalCollected = (float) $todayReceipts->sum('amount_received');
        $receiptItems = [];
        foreach ($todayReceipts as $rec) {
            $receiptItems[] = [
                'customer' => $rec->customer?->company_name ?? 'Customer',
                'amount' => (float) $rec->amount_received,
                'mode' => $rec->payment_mode ?: 'RTGS',
                'ref' => $rec->reference_number,
            ];
        }

        // 3. New Orders
        $todayOrders = SalesOrder::with(['customer', 'items'])
            ->where('tenant_id', $tenantId)
            ->whereDate('order_date', $today)
            ->get();

        $totalOrderValue = (float) $todayOrders->sum('total_amount');
        $totalOrderKg = 0;
        $orderItems = [];
        foreach ($todayOrders as $ord) {
            $qty = (float) $ord->items->sum('order_qty');
            $totalOrderKg += $qty;
            $orderItems[] = [
                'po' => $ord->po_number ?: $ord->order_number,
                'customer' => $ord->customer?->company_name ?? 'Client',
                'amount' => (float) $ord->total_amount,
                'qty' => $qty,
            ];
        }

        // 4. Tomorrow's Radar
        $tomorrowInvoices = Invoice::with(['customer', 'creditDebitNotes'])
            ->where('tenant_id', $tenantId)
            ->whereDate('due_date', $tomorrow)
            ->get()
            ->filter(fn ($i) => ! $i->is_settled && $i->adjusted_balance_due > 0);

        $totalDueTomorrow = (float) $tomorrowInvoices->sum(fn ($i) => $i->adjusted_balance_due);
        $tomorrowItems = [];
        foreach ($tomorrowInvoices as $inv) {
            $tomorrowItems[] = [
                'invoice_number' => $inv->invoice_number,
                'customer' => $inv->customer?->company_name ?? 'Customer',
                'balance_due' => (float) $inv->adjusted_balance_due,
            ];
        }

        // Formatted WhatsApp message
        $waText = "🌙 *EVENING EXECUTIVE DIGEST* — {$tenant->name}\n";
        $waText .= '📅 '.$today->format('l, d F Y')." (7:00 PM Daily Briefing)\n";
        $waText .= "━━━━━━━━━━━━━━━━━━━━\n\n";

        $waText .= "🚚 *TODAY'S FACTORY DISPATCHES*\n";
        if (! empty($shipmentItems)) {
            $waText .= '• Total Loaded: '.number_format($totalDispatchedKg).' KG ('.count($shipmentItems)." consignments)\n";
            foreach ($shipmentItems as $si) {
                $waText .= "  - LR {$si['lr']} ({$si['transporter']}): ".number_format($si['qty'])." KG {$si['product']} to {$si['destination']} ({$si['customer']})\n";
            }
        } else {
            $waText .= "• Zero dispatches loaded today.\n";
        }
        $waText .= "\n";

        $waText .= "💰 *TODAY'S CASH COLLECTIONS (RTGS/BANK)*\n";
        if (! empty($receiptItems)) {
            $waText .= '• Total Received: '.formatINR($totalCollected).' across '.count($receiptItems)." receipt(s)\n";
            foreach ($receiptItems as $ri) {
                $waText .= "  - {$ri['customer']}: ".formatINR($ri['amount'])." ({$ri['mode']})\n";
            }
        } else {
            $waText .= "• No bank credits or payment receipts recorded today.\n";
        }
        $waText .= "\n";

        $waText .= "📝 *NEW CONTRACTS BOOKED TODAY*\n";
        if (! empty($orderItems)) {
            $waText .= '• Total Booked: '.formatINR($totalOrderValue).' ('.number_format($totalOrderKg)." KG)\n";
            foreach ($orderItems as $oi) {
                $waText .= "  - PO {$oi['po']} ({$oi['customer']}): ".formatINR($oi['amount'])."\n";
            }
        } else {
            $waText .= "• No new sales contracts logged today.\n";
        }
        $waText .= "\n";

        $waText .= "🚨 *TOMORROW'S RECEIVABLES RADAR*\n";
        if (! empty($tomorrowItems)) {
            $waText .= '• Total Due Tomorrow: '.formatINR($totalDueTomorrow).' ('.count($tomorrowItems)." invoice(s))\n";
            foreach ($tomorrowItems as $ti) {
                $waText .= "  - Inv {$ti['invoice_number']} ({$ti['customer']}): ".formatINR($ti['balance_due'])."\n";
            }
        } else {
            $waText .= "• 0 customer invoices due tomorrow.\n";
        }
        $waText .= '━━━━━━━━━━━━━━━━━━━━';

        return response()->json([
            'tenant_name' => $tenant->name,
            'date_formatted' => $today->format('l, d F Y'),
            'total_dispatched_kg' => $totalDispatchedKg,
            'shipments_count' => count($shipmentItems),
            'shipment_items' => $shipmentItems,
            'total_collected' => $totalCollected,
            'receipts_count' => count($receiptItems),
            'receipt_items' => $receiptItems,
            'total_order_value' => $totalOrderValue,
            'total_order_kg' => $totalOrderKg,
            'order_items' => $orderItems,
            'total_due_tomorrow' => $totalDueTomorrow,
            'tomorrow_items' => $tomorrowItems,
            'whatsapp_text' => $waText,
        ]);
    }
}
