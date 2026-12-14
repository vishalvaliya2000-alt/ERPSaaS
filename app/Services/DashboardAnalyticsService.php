<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Sample;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardAnalyticsService
{
    public static function cacheKey(int $tenantId): string
    {
        return "dashboard_analytics_{$tenantId}";
    }

    public static function forgetTenantCache(?int $tenantId): void
    {
        if ($tenantId && $tenantId > 0) {
            Cache::forget(self::cacheKey($tenantId));
        }
    }

    /**
     * Get compiled analytics bundle for initial hydration or API responses
     */
    public function getAllAnalytics(?int $tenantId = null, array $filters = []): array
    {
        $tenantId = (int) ($tenantId ?: TenantManager::getTenantId() ?: 0);

        $dateRange = $this->resolveDateRange($filters);

        $kpis = $this->getKpis($tenantId, $dateRange, $filters);
        $yearlySales = $this->getYearlySalesTrend($tenantId, $filters);
        $monthlySales = $this->getMonthlySalesTrend($tenantId, $dateRange, $filters);
        $productMonthlyQty = $this->getProductMonthlySalesQty($tenantId, $dateRange, $filters);
        $topProducts = $this->getTopProductsByRevenue($tenantId, $dateRange, $filters, 5);
        $topCustomers = $this->getTopCustomersBySales($tenantId, $dateRange, $filters, 5);
        $collectionsVsOutstanding = $this->getCollectionsVsOutstanding($tenantId, $dateRange, $filters);
        $pipelineFunnel = $this->getSalesPipelineFunnel($tenantId);
        $receivablesAging = $this->getReceivablesAging($tenantId);
        $operationalStatus = $this->getOperationalStatus($tenantId);
        $filterOptions = $this->getFilterOptions($tenantId);

        return [
            'date_range' => [
                'period' => $filters['period'] ?? 'this_fy',
                'fy' => $filters['fy'] ?? $this->getCurrentFY(),
                'start_date' => $dateRange['start']?->toDateString(),
                'end_date' => $dateRange['end']?->toDateString(),
                'label' => $dateRange['label'],
            ],
            'kpis' => $kpis,
            'yearly_sales' => $yearlySales,
            'monthly_sales' => $monthlySales,
            'product_monthly_qty' => $productMonthlyQty,
            'top_products' => $topProducts,
            'top_customers' => $topCustomers,
            'collections_vs_outstanding' => $collectionsVsOutstanding,
            'pipeline_funnel' => $pipelineFunnel,
            'receivables_aging' => $receivablesAging,
            'operational_status' => $operationalStatus,
            'filter_options' => $filterOptions,
        ];
    }

    /**
     * Resolve start and end dates from filter parameters
     */
    public function resolveDateRange(array $filters): array
    {
        $now = Carbon::now();
        $period = $filters['period'] ?? 'this_fy';
        $fy = $filters['fy'] ?? null;

        // If explicit FY is provided without a conflicting period
        if ($fy && $fy !== 'all' && empty($filters['period'])) {
            $period = 'fy';
        }

        switch ($period) {
            case 'this_month':
                return [
                    'start' => $now->copy()->startOfMonth(),
                    'end' => $now->copy()->endOfMonth(),
                    'label' => $now->format('F Y'),
                ];
            case 'last_month':
                $lastMonth = $now->copy()->subMonth();

                return [
                    'start' => $lastMonth->copy()->startOfMonth(),
                    'end' => $lastMonth->copy()->endOfMonth(),
                    'label' => $lastMonth->format('F Y'),
                ];
            case 'this_quarter':
                $qStart = $now->copy()->firstOfQuarter();
                $qEnd = $now->copy()->lastOfQuarter();

                return [
                    'start' => $qStart,
                    'end' => $qEnd,
                    'label' => 'Q'.ceil($now->month / 3).' ('.$qStart->format('M').' - '.$qEnd->format('M Y').')',
                ];
            case 'last_fy':
                $currentYear = ($now->month >= 4) ? $now->year : $now->year - 1;
                $lastYear = $currentYear - 1;

                return [
                    'start' => Carbon::create($lastYear, 4, 1)->startOfDay(),
                    'end' => Carbon::create($lastYear + 1, 3, 31)->endOfDay(),
                    'label' => 'FY '.$lastYear.'-'.substr((string) ($lastYear + 1), 2),
                ];
            case 'all':
                return [
                    'start' => null,
                    'end' => null,
                    'label' => 'All Time',
                ];
            case 'fy':
                if ($fy && preg_match('/^(\d{4})-(\d{2})$/', $fy, $m)) {
                    $y1 = (int) $m[1];

                    return [
                        'start' => Carbon::create($y1, 4, 1)->startOfDay(),
                        'end' => Carbon::create($y1 + 1, 3, 31)->endOfDay(),
                        'label' => 'FY '.$fy,
                    ];
                }
                // Fallthrough to this_fy
            case 'this_fy':
            default:
                $startYear = ($now->month >= 4) ? $now->year : $now->year - 1;

                return [
                    'start' => Carbon::create($startYear, 4, 1)->startOfDay(),
                    'end' => Carbon::create($startYear + 1, 3, 31)->endOfDay(),
                    'label' => 'FY '.$startYear.'-'.substr((string) ($startYear + 1), 2),
                ];
        }
    }

    /**
     * Get current Indian Financial Year string (e.g. "2026-27")
     */
    public function getCurrentFY(): string
    {
        $now = Carbon::now();
        $startYear = ($now->month >= 4) ? $now->year : $now->year - 1;

        return $startYear.'-'.substr((string) ($startYear + 1), 2);
    }

    /**
     * Subquery aggregating active Credit & Debit notes per invoice for a tenant.
     */
    private function cdnAggSubquery(int $tenantId): Builder
    {
        return DB::table('credit_debit_notes')
            ->where('tenant_id', $tenantId)
            ->where('status', '!=', 'CANCELLED')
            ->whereNotNull('invoice_id')
            ->groupBy('invoice_id')
            ->selectRaw("
                invoice_id,
                COALESCE(SUM(CASE WHEN note_type IN ('DEBIT_NOTE', 'DEBIT') THEN total_amount ELSE 0 END), 0) AS debit_sum,
                COALESCE(SUM(CASE WHEN note_type IN ('CREDIT_NOTE', 'CREDIT') THEN total_amount ELSE 0 END), 0) AS credit_sum
            ");
    }

    /**
     * Portable SQL expression for per-invoice adjusted receivable balance.
     */
    private function adjustedBalanceSql(): string
    {
        $rawAdjTotal = '(i.total_amount + COALESCE(cdn.debit_sum, 0) - COALESCE(cdn.credit_sum, 0))';
        $clampedTotal = "(CASE WHEN {$rawAdjTotal} > 0 THEN {$rawAdjTotal} ELSE 0 END)";
        $rawBal = "({$clampedTotal} - i.amount_received)";

        return "(CASE WHEN {$rawBal} > 0 THEN ROUND({$rawBal}, 2) ELSE 0 END)";
    }

    private function isSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    private function yearMonthExpr(string $col): string
    {
        return $this->isSqlite()
            ? "strftime('%Y-%m', {$col})"
            : "DATE_FORMAT({$col}, '%Y-%m')";
    }

    private function yearExpr(string $col): string
    {
        return $this->isSqlite()
            ? "CAST(strftime('%Y', {$col}) AS INTEGER)"
            : "YEAR({$col})";
    }

    private function monthExpr(string $col): string
    {
        return $this->isSqlite()
            ? "CAST(strftime('%m', {$col}) AS INTEGER)"
            : "MONTH({$col})";
    }

    private function dateOnlyExpr(string $col): string
    {
        return $this->isSqlite()
            ? "date({$col})"
            : "DATE({$col})";
    }

    private function overdueDaysExpr(string $dueCol): string
    {
        return $this->isSqlite()
            ? "CAST(julianday(?) - julianday(date({$dueCol})) AS INTEGER)"
            : "DATEDIFF(?, DATE({$dueCol}))";
    }

    /**
     * Top KPI Bento (SQL-aggregated metrics)
     */
    public function getKpis(int $tenantId, array $dateRange, array $filters): array
    {
        $now = Carbon::now();
        $startOfMonth = $now->copy()->startOfMonth()->toDateTimeString();
        $endOfMonth = $now->copy()->endOfMonth()->toDateTimeString();
        $startOfLastMonth = $now->copy()->subMonth()->startOfMonth()->toDateTimeString();
        $endOfLastMonth = $now->copy()->subMonth()->endOfMonth()->toDateTimeString();
        $nowDate = $now->toDateString();

        // 1. Filtered Total Invoiced Sales
        $invQuery = Invoice::where('tenant_id', $tenantId);
        $this->applyInvoiceFilters($invQuery, $dateRange, $filters);
        $totalSales = (float) $invQuery->sum('total_amount');

        // 2. Single SQL aggregate across tenant invoices for all-time sales, MoM, AR, overdue AR, paid/pending counts
        $adjBalSql = $this->adjustedBalanceSql();
        $dueDateSql = $this->dateOnlyExpr('i.due_date');
        $cdnSub = $this->cdnAggSubquery($tenantId);

        $invAgg = DB::table('invoices as i')
            ->leftJoinSub($cdnSub, 'cdn', fn ($join) => $join->on('cdn.invoice_id', '=', 'i.id'))
            ->where('i.tenant_id', $tenantId)
            ->selectRaw("
                COALESCE(SUM(i.total_amount), 0) AS all_time_sales,
                COALESCE(SUM(CASE WHEN i.invoice_date BETWEEN ? AND ? THEN i.total_amount ELSE 0 END), 0) AS this_month_sales,
                COALESCE(SUM(CASE WHEN i.invoice_date BETWEEN ? AND ? THEN i.total_amount ELSE 0 END), 0) AS last_month_sales,
                COALESCE(SUM({$adjBalSql}), 0) AS outstanding_ar,
                COALESCE(SUM(CASE WHEN i.due_date IS NOT NULL AND {$dueDateSql} < ? THEN {$adjBalSql} ELSE 0 END), 0) AS overdue_ar,
                SUM(CASE WHEN {$adjBalSql} <= 0 AND (i.amount_received > 0 OR COALESCE(cdn.credit_sum, 0) > 0 OR i.status = 'PAID') THEN 1 ELSE 0 END) AS paid_invoices_count,
                SUM(CASE WHEN {$adjBalSql} > 0 THEN 1 ELSE 0 END) AS pending_invoices_count
            ", [$startOfMonth, $endOfMonth, $startOfLastMonth, $endOfLastMonth, $nowDate])
            ->first();

        $allTimeSales = round((float) ($invAgg->all_time_sales ?? 0), 2);
        $thisMonthSales = round((float) ($invAgg->this_month_sales ?? 0), 2);
        $lastMonthSales = round((float) ($invAgg->last_month_sales ?? 0), 2);
        $outstandingAR = round((float) ($invAgg->outstanding_ar ?? 0), 2);
        $overdueAR = round((float) ($invAgg->overdue_ar ?? 0), 2);
        $paidInvoicesCount = (int) ($invAgg->paid_invoices_count ?? 0);
        $pendingInvoicesCount = (int) ($invAgg->pending_invoices_count ?? 0);

        $momGrowth = 0;
        if ($lastMonthSales > 0) {
            $momGrowth = round((($thisMonthSales - $lastMonthSales) / $lastMonthSales) * 100, 1);
        } elseif ($thisMonthSales > 0) {
            $momGrowth = 100;
        }

        // 3. Total Collections (Filtered + All-Time in 1 conditional SQL aggregate)
        $hasCustFilter = ! empty($filters['customer_id']) && $filters['customer_id'] !== 'all';
        $rcpAggQuery = DB::table('payment_receipts')
            ->where('tenant_id', $tenantId)
            ->where('payment_mode', '!=', 'ADVANCE_OFFSET');

        if ($dateRange['start'] && $dateRange['end']) {
            if ($hasCustFilter) {
                $rcpAggQuery->selectRaw(
                    'COALESCE(SUM(CASE WHEN receipt_date BETWEEN ? AND ? AND customer_id = ? THEN amount_received ELSE 0 END), 0) AS filtered_collections,
                     COALESCE(SUM(amount_received), 0) AS all_time_collections',
                    [$dateRange['start']->toDateTimeString(), $dateRange['end']->toDateTimeString(), (int) $filters['customer_id']]
                );
            } else {
                $rcpAggQuery->selectRaw(
                    'COALESCE(SUM(CASE WHEN receipt_date BETWEEN ? AND ? THEN amount_received ELSE 0 END), 0) AS filtered_collections,
                     COALESCE(SUM(amount_received), 0) AS all_time_collections',
                    [$dateRange['start']->toDateTimeString(), $dateRange['end']->toDateTimeString()]
                );
            }
        } elseif ($hasCustFilter) {
            $rcpAggQuery->selectRaw(
                'COALESCE(SUM(CASE WHEN customer_id = ? THEN amount_received ELSE 0 END), 0) AS filtered_collections,
                 COALESCE(SUM(amount_received), 0) AS all_time_collections',
                [(int) $filters['customer_id']]
            );
        } else {
            $rcpAggQuery->selectRaw(
                'COALESCE(SUM(amount_received), 0) AS filtered_collections,
                 COALESCE(SUM(amount_received), 0) AS all_time_collections'
            );
        }

        $rcpAgg = $rcpAggQuery->first();
        $totalCollections = (float) ($rcpAgg->filtered_collections ?? 0);
        $allTimeCollections = (float) ($rcpAgg->all_time_collections ?? 0);
        $collectionRate = $allTimeSales > 0 ? round(($allTimeCollections / $allTimeSales) * 100, 1) : 0;

        // 4. Active Sales Orders / Open Commitments (1 query)
        $activeOrdersQuery = SalesOrder::where('tenant_id', $tenantId)
            ->whereIn('status', ['PENDING', 'CONFIRMED', 'PARTIALLY_DISPATCHED', 'IN_PRODUCTION']);
        if ($hasCustFilter) {
            $activeOrdersQuery->where('customer_id', $filters['customer_id']);
        }
        $activeOrdersStats = $activeOrdersQuery->selectRaw('COUNT(*) as cnt, COALESCE(SUM(total_amount), 0) as val')->first();
        $activeOrdersCount = (int) ($activeOrdersStats->cnt ?? 0);
        $activeOrdersValue = (float) ($activeOrdersStats->val ?? 0);

        // 5. Open order lines & pending qty (1 query)
        $soLineStats = SalesOrderItem::where('tenant_id', $tenantId)
            ->whereIn('status', ['PENDING', 'PARTIAL'])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(balance_qty), 0) as qty')
            ->first();
        $openOrderLines = (int) ($soLineStats->cnt ?? 0);
        $pendingDispatchQty = (float) ($soLineStats->qty ?? 0);

        // 6. Active Leads & Pipeline + Samples in Trial
        $leadStats = Lead::where('tenant_id', $tenantId)
            ->whereNotIn('stage', ['WON', 'LOST'])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(estimated_value), 0) as val')
            ->first();
        $activeLeadsCount = (int) ($leadStats->cnt ?? 0);
        $pipelineValue = (float) ($leadStats->val ?? 0);
        $samplesInTrial = Sample::where('tenant_id', $tenantId)
            ->whereIn('trial_status', ['Pending', 'Pending Evaluation', 'In Trial'])
            ->count();

        return [
            'total_sales' => $totalSales,
            'all_time_sales' => $allTimeSales,
            'this_month_sales' => $thisMonthSales,
            'last_month_sales' => $lastMonthSales,
            'mom_growth_pct' => $momGrowth,
            'outstanding_ar' => $outstandingAR,
            'overdue_ar' => $overdueAR,
            'total_collections' => $totalCollections,
            'all_time_collections' => $allTimeCollections,
            'collection_rate_pct' => $collectionRate,
            'active_orders_count' => $activeOrdersCount,
            'active_orders_value' => $activeOrdersValue,
            'open_order_lines' => $openOrderLines,
            'pending_dispatch_qty' => $pendingDispatchQty,
            'active_leads_count' => $activeLeadsCount,
            'pipeline_value' => $pipelineValue,
            'samples_in_trial_count' => $samplesInTrial,
            'paid_invoices_count' => $paidInvoicesCount,
            'pending_invoices_count' => $pendingInvoicesCount,
        ];
    }

    /**
     * Yearly Sales Historical Trend (SQL GROUP BY FY start year)
     */
    public function getYearlySalesTrend(int $tenantId, array $filters): array
    {
        $yrExpr = $this->yearExpr('invoice_date');
        $moExpr = $this->monthExpr('invoice_date');
        $fyStartExpr = "(CASE WHEN {$moExpr} >= 4 THEN {$yrExpr} ELSE ({$yrExpr} - 1) END)";

        $rows = DB::table('invoices')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('invoice_date')
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('customer_id', (int) $filters['customer_id']);
            })
            ->when(! empty($filters['product_id']) && $filters['product_id'] !== 'all', function ($q) use ($tenantId, $filters) {
                $q->whereExists(function ($sub) use ($tenantId, $filters) {
                    $sub->select(DB::raw(1))
                        ->from('invoice_items as ii')
                        ->whereColumn('ii.invoice_id', 'invoices.id')
                        ->where('ii.tenant_id', $tenantId)
                        ->where('ii.product_id', (int) $filters['product_id']);
                });
            })
            ->selectRaw("{$fyStartExpr} AS fy_start_year, COALESCE(SUM(total_amount), 0) AS total_sales, COUNT(*) AS invoice_count")
            ->groupByRaw($fyStartExpr)
            ->get();

        $fyGroups = [];
        foreach ($rows as $r) {
            $startYear = (int) $r->fy_start_year;
            $fyKey = 'FY '.$startYear.'-'.substr((string) ($startYear + 1), 2);
            $fyGroups[$fyKey] = [
                'fy' => $fyKey,
                'start_year' => $startYear,
                'total_sales' => (float) $r->total_sales,
                'invoice_count' => (int) $r->invoice_count,
            ];
        }

        // Ensure at least recent 3 FYs exist for visualization
        $now = Carbon::now();
        $currStartYear = ($now->month >= 4) ? $now->year : $now->year - 1;
        for ($y = $currStartYear - 2; $y <= $currStartYear; $y++) {
            $key = 'FY '.$y.'-'.substr((string) ($y + 1), 2);
            if (! isset($fyGroups[$key])) {
                $fyGroups[$key] = [
                    'fy' => $key,
                    'start_year' => $y,
                    'total_sales' => 0.0,
                    'invoice_count' => 0,
                ];
            }
        }

        usort($fyGroups, fn ($a, $b) => $a['start_year'] <=> $b['start_year']);

        return [
            'labels' => array_column($fyGroups, 'fy'),
            'values' => array_column($fyGroups, 'total_sales'),
            'counts' => array_column($fyGroups, 'invoice_count'),
        ];
    }

    /**
     * Monthly Sales Trend for the selected FY (Apr-Mar) via SQL GROUP BY
     */
    public function getMonthlySalesTrend(int $tenantId, array $dateRange, array $filters): array
    {
        $now = Carbon::now();
        $startYear = ($now->month >= 4) ? $now->year : $now->year - 1;
        if (! empty($filters['fy']) && preg_match('/^(\d{4})-(\d{2})$/', $filters['fy'], $m)) {
            $startYear = (int) $m[1];
        }

        $months = [];
        $labels = [];
        $keys = [];
        $currentMonthKey = $now->format('Y-m');

        for ($i = 0; $i < 12; $i++) {
            $mNum = ($i + 4 <= 12) ? ($i + 4) : ($i + 4 - 12);
            $yNum = ($i + 4 <= 12) ? $startYear : ($startYear + 1);
            $dt = Carbon::create($yNum, $mNum, 1);
            $key = $dt->format('Y-m');
            $keys[] = $key;
            $labels[] = $dt->format('M');
            $months[$key] = [
                'month_name' => $dt->format('M Y'),
                'short_label' => $dt->format('M'),
                'year_month' => $key,
                'sales' => 0.0,
                'invoice_count' => 0,
                'is_current' => ($key === $currentMonthKey),
            ];
        }

        $ymExpr = $this->yearMonthExpr('invoice_date');
        $rows = DB::table('invoices')
            ->where('tenant_id', $tenantId)
            ->whereBetween('invoice_date', [
                Carbon::create($startYear, 4, 1)->startOfDay()->toDateTimeString(),
                Carbon::create($startYear + 1, 3, 31)->endOfDay()->toDateTimeString(),
            ])
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('customer_id', (int) $filters['customer_id']);
            })
            ->when(! empty($filters['product_id']) && $filters['product_id'] !== 'all', function ($q) use ($tenantId, $filters) {
                $q->whereExists(function ($sub) use ($tenantId, $filters) {
                    $sub->select(DB::raw(1))
                        ->from('invoice_items as ii')
                        ->whereColumn('ii.invoice_id', 'invoices.id')
                        ->where('ii.tenant_id', $tenantId)
                        ->where('ii.product_id', (int) $filters['product_id']);
                });
            })
            ->selectRaw("{$ymExpr} AS ym, COALESCE(SUM(total_amount), 0) AS total_sales, COUNT(*) AS invoice_count")
            ->groupByRaw($ymExpr)
            ->get();

        foreach ($rows as $row) {
            $key = (string) $row->ym;
            if (isset($months[$key])) {
                $months[$key]['sales'] = (float) $row->total_sales;
                $months[$key]['invoice_count'] = (int) $row->invoice_count;
            }
        }

        return [
            'labels' => $labels,
            'keys' => $keys,
            'values' => array_values(array_column($months, 'sales')),
            'counts' => array_values(array_column($months, 'invoice_count')),
            'current_month_index' => array_search($currentMonthKey, $keys),
            'fy_label' => 'FY '.$startYear.'-'.substr((string) ($startYear + 1), 2),
        ];
    }

    /**
     * Product-wise Monthly Sales Quantity (KG) via SQL JOIN + GROUP BY
     */
    public function getProductMonthlySalesQty(int $tenantId, array $dateRange, array $filters): array
    {
        $now = Carbon::now();
        $startYear = ($now->month >= 4) ? $now->year : $now->year - 1;
        if (! empty($filters['fy']) && preg_match('/^(\d{4})-(\d{2})$/', $filters['fy'], $m)) {
            $startYear = (int) $m[1];
        }

        $keys = [];
        $labels = [];
        for ($i = 0; $i < 12; $i++) {
            $mNum = ($i + 4 <= 12) ? ($i + 4) : ($i + 4 - 12);
            $yNum = ($i + 4 <= 12) ? $startYear : ($startYear + 1);
            $dt = Carbon::create($yNum, $mNum, 1);
            $keys[] = $dt->format('Y-m');
            $labels[] = $dt->format('M');
        }

        $ymExpr = $this->yearMonthExpr('i.invoice_date');
        $rows = DB::table('invoice_items as ii')
            ->join('invoices as i', function ($join) use ($tenantId) {
                $join->on('i.id', '=', 'ii.invoice_id')->where('i.tenant_id', '=', $tenantId);
            })
            ->leftJoin('products as p', 'p.id', '=', 'ii.product_id')
            ->where('ii.tenant_id', $tenantId)
            ->whereBetween('i.invoice_date', [
                Carbon::create($startYear, 4, 1)->startOfDay()->toDateTimeString(),
                Carbon::create($startYear + 1, 3, 31)->endOfDay()->toDateTimeString(),
            ])
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('i.customer_id', (int) $filters['customer_id']);
            })
            ->when(! empty($filters['product_id']) && $filters['product_id'] !== 'all', function ($q) use ($filters) {
                $q->where('ii.product_id', (int) $filters['product_id']);
            })
            ->selectRaw("COALESCE(ii.product_id, 0) AS prod_id, p.product_name, {$ymExpr} AS ym, COALESCE(SUM(ii.quantity), 0) AS total_qty")
            ->groupByRaw("COALESCE(ii.product_id, 0), p.product_name, {$ymExpr}")
            ->get();

        $monthlyAggregates = array_fill_keys($keys, 0.0);
        $byProduct = [];

        foreach ($rows as $row) {
            $mKey = (string) $row->ym;
            if (! in_array($mKey, $keys, true)) {
                continue;
            }

            $prodId = (int) $row->prod_id;
            $prodName = $row->product_name ?: 'Other Dehydrated Items';
            $qty = (float) $row->total_qty;

            if (! isset($byProduct[$prodId])) {
                $byProduct[$prodId] = [
                    'product_id' => $prodId,
                    'product_name' => $prodName,
                    'total_qty' => 0.0,
                    'monthly' => array_fill_keys($keys, 0.0),
                ];
            }

            $byProduct[$prodId]['monthly'][$mKey] += $qty;
            $byProduct[$prodId]['total_qty'] += $qty;
            $monthlyAggregates[$mKey] += $qty;
        }

        uasort($byProduct, fn ($a, $b) => $b['total_qty'] <=> $a['total_qty']);

        $palette = ['#091315', '#D7FF53', '#3B82F6', '#10B981', '#F59E0B', '#8B5CF6'];
        $datasets = [];
        $idx = 0;

        foreach ($byProduct as $pData) {
            $color = $palette[$idx % count($palette)];
            $datasets[] = [
                'label' => $pData['product_name'],
                'data' => array_values($pData['monthly']),
                'borderColor' => $color,
                'backgroundColor' => ($color === '#D7FF53') ? 'rgba(215, 255, 83, 0.4)' : $color,
                'total_qty' => $pData['total_qty'],
            ];
            $idx++;
            if ($idx >= 5) {
                break;
            }
        }

        return [
            'labels' => $labels,
            'keys' => $keys,
            'total_monthly_qty' => array_values($monthlyAggregates),
            'datasets' => $datasets,
            'products_list' => array_values(array_map(fn ($p) => [
                'id' => $p['product_id'],
                'name' => $p['product_name'],
                'total_qty' => $p['total_qty'],
            ], $byProduct)),
        ];
    }

    /**
     * Top Products by Revenue via SQL JOIN + GROUP BY + ORDER BY
     */
    public function getTopProductsByRevenue(int $tenantId, array $dateRange, array $filters, int $limit = 5): array
    {
        $rows = DB::table('invoice_items as ii')
            ->join('invoices as i', function ($join) use ($tenantId) {
                $join->on('i.id', '=', 'ii.invoice_id')->where('i.tenant_id', '=', $tenantId);
            })
            ->leftJoin('products as p', 'p.id', '=', 'ii.product_id')
            ->where('ii.tenant_id', $tenantId)
            ->when($dateRange['start'] && $dateRange['end'], function ($q) use ($dateRange) {
                $q->whereBetween('i.invoice_date', [$dateRange['start']->toDateTimeString(), $dateRange['end']->toDateTimeString()]);
            })
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('i.customer_id', (int) $filters['customer_id']);
            })
            ->when(! empty($filters['product_id']) && $filters['product_id'] !== 'all', function ($q) use ($filters) {
                $q->where('ii.product_id', (int) $filters['product_id']);
            })
            ->selectRaw('COALESCE(ii.product_id, 0) AS prod_id, p.product_name, p.product_code, p.uom, COALESCE(SUM(ii.amount), 0) AS revenue, COALESCE(SUM(ii.quantity), 0) AS quantity')
            ->groupByRaw('COALESCE(ii.product_id, 0), p.product_name, p.product_code, p.uom')
            ->orderByDesc('revenue')
            ->get();

        $totalRevenueAll = 0.0;
        $all = [];
        foreach ($rows as $row) {
            $rev = (float) $row->revenue;
            $totalRevenueAll += $rev;
            $all[] = [
                'product_id' => (int) $row->prod_id,
                'product_name' => $row->product_name ?: 'Standard Dehydrated Item',
                'product_code' => $row->product_code ?: 'PRD',
                'revenue' => $rev,
                'quantity' => (float) $row->quantity,
                'uom' => $row->uom ?: 'KG',
            ];
        }

        $top = array_slice($all, 0, $limit);
        foreach ($top as &$prod) {
            $prod['share_pct'] = $totalRevenueAll > 0 ? round(($prod['revenue'] / $totalRevenueAll) * 100, 1) : 0;
        }

        return [
            'labels' => array_column($top, 'product_name'),
            'values' => array_column($top, 'revenue'),
            'quantities' => array_column($top, 'quantity'),
            'items' => $top,
            'total_revenue' => $totalRevenueAll,
        ];
    }

    /**
     * Top Customers by Sales Turnover via SQL JOIN + GROUP BY + ORDER BY
     */
    public function getTopCustomersBySales(int $tenantId, array $dateRange, array $filters, int $limit = 5): array
    {
        $adjBalSql = $this->adjustedBalanceSql();
        $cdnSub = $this->cdnAggSubquery($tenantId);

        $rows = DB::table('invoices as i')
            ->leftJoin('customers as c', 'c.id', '=', 'i.customer_id')
            ->leftJoinSub($cdnSub, 'cdn', fn ($join) => $join->on('cdn.invoice_id', '=', 'i.id'))
            ->where('i.tenant_id', $tenantId)
            ->when($dateRange['start'] && $dateRange['end'], function ($q) use ($dateRange) {
                $q->whereBetween('i.invoice_date', [$dateRange['start']->toDateTimeString(), $dateRange['end']->toDateTimeString()]);
            })
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('i.customer_id', (int) $filters['customer_id']);
            })
            ->when(! empty($filters['product_id']) && $filters['product_id'] !== 'all', function ($q) use ($filters, $tenantId) {
                $q->whereExists(function ($sub) use ($filters, $tenantId) {
                    $sub->selectRaw('1')
                        ->from('invoice_items as ii')
                        ->whereColumn('ii.invoice_id', 'i.id')
                        ->where('ii.tenant_id', $tenantId)
                        ->where('ii.product_id', (int) $filters['product_id']);
                });
            })
            ->selectRaw("
                COALESCE(i.customer_id, 0) AS cust_id,
                c.company_name,
                c.city,
                COALESCE(SUM(i.total_amount), 0) AS billed_amount,
                COALESCE(SUM(i.amount_received), 0) AS received_amount,
                COALESCE(SUM({$adjBalSql}), 0) AS balance_due,
                COUNT(*) AS invoice_count
            ")
            ->groupByRaw('COALESCE(i.customer_id, 0), c.company_name, c.city')
            ->orderByDesc('billed_amount')
            ->get();

        $totalBilledAll = 0.0;
        $all = [];
        foreach ($rows as $row) {
            $billed = (float) $row->billed_amount;
            $totalBilledAll += $billed;
            $all[] = [
                'customer_id' => (int) $row->cust_id,
                'customer_name' => $row->company_name ?: 'Direct Counterparty',
                'city' => $row->city ?: '',
                'billed_amount' => $billed,
                'received_amount' => (float) $row->received_amount,
                'balance_due' => (float) $row->balance_due,
                'invoice_count' => (int) $row->invoice_count,
            ];
        }

        $top = array_slice($all, 0, $limit);
        foreach ($top as &$cust) {
            $cust['share_pct'] = $totalBilledAll > 0 ? round(($cust['billed_amount'] / $totalBilledAll) * 100, 1) : 0;
            $cust['recovery_pct'] = $cust['billed_amount'] > 0 ? round(($cust['received_amount'] / $cust['billed_amount']) * 100, 1) : 0;
        }

        return [
            'labels' => array_column($top, 'customer_name'),
            'values' => array_column($top, 'billed_amount'),
            'items' => $top,
            'total_billed' => $totalBilledAll,
        ];
    }

    /**
     * Collections vs Outstanding Cash Flow Health (Monthly SQL GROUP BY)
     */
    public function getCollectionsVsOutstanding(int $tenantId, array $dateRange, array $filters): array
    {
        $now = Carbon::now();
        $startYear = ($now->month >= 4) ? $now->year : $now->year - 1;
        if (! empty($filters['fy']) && preg_match('/^(\d{4})-(\d{2})$/', $filters['fy'], $m)) {
            $startYear = (int) $m[1];
        }

        $keys = [];
        $labels = [];
        $monthly = [];

        for ($i = 0; $i < 12; $i++) {
            $mNum = ($i + 4 <= 12) ? ($i + 4) : ($i + 4 - 12);
            $yNum = ($i + 4 <= 12) ? $startYear : ($startYear + 1);
            $dt = Carbon::create($yNum, $mNum, 1);
            $key = $dt->format('Y-m');
            $keys[] = $key;
            $labels[] = $dt->format('M');
            $monthly[$key] = [
                'invoiced' => 0.0,
                'collected' => 0.0,
                'outstanding' => 0.0,
            ];
        }

        $fyStart = Carbon::create($startYear, 4, 1)->startOfDay()->toDateTimeString();
        $fyEnd = Carbon::create($startYear + 1, 3, 31)->endOfDay()->toDateTimeString();

        $adjBalSql = $this->adjustedBalanceSql();
        $invYmExpr = $this->yearMonthExpr('i.invoice_date');
        $invRows = DB::table('invoices as i')
            ->leftJoinSub($this->cdnAggSubquery($tenantId), 'cdn', fn ($join) => $join->on('cdn.invoice_id', '=', 'i.id'))
            ->where('i.tenant_id', $tenantId)
            ->whereBetween('i.invoice_date', [$fyStart, $fyEnd])
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('i.customer_id', (int) $filters['customer_id']);
            })
            ->when(! empty($filters['product_id']) && $filters['product_id'] !== 'all', function ($q) use ($tenantId, $filters) {
                $q->whereExists(function ($sub) use ($tenantId, $filters) {
                    $sub->select(DB::raw(1))
                        ->from('invoice_items as ii')
                        ->whereColumn('ii.invoice_id', 'i.id')
                        ->where('ii.tenant_id', $tenantId)
                        ->where('ii.product_id', (int) $filters['product_id']);
                });
            })
            ->selectRaw("{$invYmExpr} AS ym, COALESCE(SUM(i.total_amount), 0) AS invoiced, COALESCE(SUM({$adjBalSql}), 0) AS outstanding")
            ->groupByRaw($invYmExpr)
            ->get();

        foreach ($invRows as $row) {
            $k = (string) $row->ym;
            if (isset($monthly[$k])) {
                $monthly[$k]['invoiced'] = (float) $row->invoiced;
                $monthly[$k]['outstanding'] = (float) $row->outstanding;
            }
        }

        $rcpYmExpr = $this->yearMonthExpr('receipt_date');
        $rcpRows = DB::table('payment_receipts')
            ->where('tenant_id', $tenantId)
            ->where('payment_mode', '!=', 'ADVANCE_OFFSET')
            ->whereBetween('receipt_date', [$fyStart, $fyEnd])
            ->when(! empty($filters['customer_id']) && $filters['customer_id'] !== 'all', function ($q) use ($filters) {
                $q->where('customer_id', (int) $filters['customer_id']);
            })
            ->selectRaw("{$rcpYmExpr} AS ym, COALESCE(SUM(amount_received), 0) AS collected")
            ->groupByRaw($rcpYmExpr)
            ->get();

        foreach ($rcpRows as $row) {
            $k = (string) $row->ym;
            if (isset($monthly[$k])) {
                $monthly[$k]['collected'] = (float) $row->collected;
            }
        }

        return [
            'labels' => $labels,
            'keys' => $keys,
            'invoiced' => array_values(array_column($monthly, 'invoiced')),
            'collected' => array_values(array_column($monthly, 'collected')),
            'outstanding' => array_values(array_column($monthly, 'outstanding')),
        ];
    }

    /**
     * Sales Pipeline Funnel via SQL GROUP BY stage
     */
    public function getSalesPipelineFunnel(int $tenantId): array
    {
        $stages = [
            'LEAD' => [
                'stage_key' => 'LEAD',
                'name' => 'Inquiries & RFQs',
                'description' => 'Initial lead inquiries & buyer RFQs',
                'count' => 0,
                'value' => 0.0,
                'color' => '#64748B',
            ],
            'SAMPLE_REQUESTED' => [
                'stage_key' => 'SAMPLE_REQUESTED',
                'name' => 'Sample Trial & COA',
                'description' => 'Lab evaluation & trial dispatch',
                'count' => 0,
                'value' => 0.0,
                'color' => '#3B82F6',
            ],
            'QUOTATION_SENT' => [
                'stage_key' => 'QUOTATION_SENT',
                'name' => 'Quotation & Proforma',
                'description' => 'Rate quotation & spec sheets shared',
                'count' => 0,
                'value' => 0.0,
                'color' => '#F59E0B',
            ],
            'NEGOTIATION' => [
                'stage_key' => 'NEGOTIATION',
                'name' => 'Commercial Negotiation',
                'description' => 'Payment terms & volume closure',
                'count' => 0,
                'value' => 0.0,
                'color' => '#8B5CF6',
            ],
            'WON' => [
                'stage_key' => 'WON',
                'name' => 'Closed Won (Clients)',
                'description' => 'Converted purchase contract',
                'count' => 0,
                'value' => 0.0,
                'color' => '#10B981',
            ],
        ];

        $rows = DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->selectRaw('stage, COUNT(*) AS cnt, COALESCE(SUM(estimated_value), 0) AS total_val')
            ->groupBy('stage')
            ->get();

        $totalPipelineValue = 0.0;
        $totalLeads = 0;
        $lostLeadsCount = 0;

        foreach ($rows as $row) {
            $cnt = (int) $row->cnt;
            $val = (float) $row->total_val;
            $stg = $row->stage ?? 'LEAD';
            if (isset($stages[$stg])) {
                $totalLeads += $cnt;
                $stages[$stg]['count'] = $cnt;
                $stages[$stg]['value'] = $val;
                $totalPipelineValue += $val;
            } elseif ($stg === 'LOST') {
                $lostLeadsCount += $cnt;
            }
        }

        $stagesList = array_values($stages);
        $prevCount = 0;
        foreach ($stagesList as $idx => &$s) {
            $s['share_pct'] = $totalLeads > 0 ? round(($s['count'] / $totalLeads) * 100, 1) : 0;
            $s['conversion_rate'] = ($idx === 0) ? 100 : (($prevCount > 0) ? round(($s['count'] / $prevCount) * 100, 1) : 0);
            $prevCount = $s['count'];
        }

        return [
            'stages' => $stagesList,
            'total_leads_count' => $totalLeads,
            'lost_leads_count' => $lostLeadsCount,
            'total_pipeline_value' => $totalPipelineValue,
        ];
    }

    /**
     * Receivables Aging Analysis Buckets computed directly in SQL
     */
    public function getReceivablesAging(int $tenantId): array
    {
        $todayStr = Carbon::today()->toDateString();

        $buckets = [
            'not_due' => [
                'key' => 'not_due',
                'label' => 'Current / Not Due',
                'subtext' => 'Payment term active',
                'count' => 0,
                'amount' => 0.0,
                'badge_class' => 'bg-emerald-50 text-emerald-700 border-emerald-200',
                'bar_color' => '#10B981',
            ],
            '1_15' => [
                'key' => '1_15',
                'label' => '1–15 Days Overdue',
                'subtext' => 'Gentle reminder window',
                'count' => 0,
                'amount' => 0.0,
                'badge_class' => 'bg-amber-50 text-amber-700 border-amber-200',
                'bar_color' => '#F59E0B',
            ],
            '16_30' => [
                'key' => '16_30',
                'label' => '16–30 Days Overdue',
                'subtext' => 'Priority follow-up',
                'count' => 0,
                'amount' => 0.0,
                'badge_class' => 'bg-orange-50 text-orange-700 border-orange-200',
                'bar_color' => '#F97316',
            ],
            '31_60' => [
                'key' => '31_60',
                'label' => '31–60 Days Overdue',
                'subtext' => 'Escalation required',
                'count' => 0,
                'amount' => 0.0,
                'badge_class' => 'bg-rose-50 text-rose-700 border-rose-200',
                'bar_color' => '#EF4444',
            ],
            '60_plus' => [
                'key' => '60_plus',
                'label' => '60+ Days Overdue',
                'subtext' => 'Critical credit hold',
                'count' => 0,
                'amount' => 0.0,
                'badge_class' => 'bg-red-100 text-red-900 border-red-300 font-black',
                'bar_color' => '#991B1B',
            ],
        ];

        $adjBalSql = $this->adjustedBalanceSql();
        $dueDateSql = $this->dateOnlyExpr('i.due_date');
        $daysSql = $this->overdueDaysExpr('i.due_date');

        $bucketExpr = "CASE
            WHEN i.due_date IS NULL OR {$dueDateSql} >= ? THEN 'not_due'
            WHEN ({$daysSql}) <= 15 THEN '1_15'
            WHEN ({$daysSql}) <= 30 THEN '16_30'
            WHEN ({$daysSql}) <= 60 THEN '31_60'
            ELSE '60_plus'
        END";

        $agingSub = DB::table('invoices as i')
            ->leftJoinSub($this->cdnAggSubquery($tenantId), 'cdn', fn ($join) => $join->on('cdn.invoice_id', '=', 'i.id'))
            ->where('i.tenant_id', $tenantId)
            ->whereRaw("{$adjBalSql} > 0")
            ->selectRaw("{$bucketExpr} AS bucket_key, {$adjBalSql} AS adj_balance", [$todayStr, $todayStr, $todayStr, $todayStr]);

        $rows = DB::query()
            ->fromSub($agingSub, 'aging_rows')
            ->selectRaw('bucket_key, COUNT(*) AS cnt, COALESCE(SUM(adj_balance), 0) AS amount')
            ->groupBy('bucket_key')
            ->get();

        $totalOutstanding = 0.0;
        $totalCount = 0;

        foreach ($rows as $row) {
            $key = (string) $row->bucket_key;
            $amt = (float) $row->amount;
            $cnt = (int) $row->cnt;
            $totalOutstanding += $amt;
            $totalCount += $cnt;
            if (isset($buckets[$key])) {
                $buckets[$key]['count'] = $cnt;
                $buckets[$key]['amount'] = $amt;
            }
        }

        $list = array_values($buckets);
        foreach ($list as &$b) {
            $b['share_pct'] = $totalOutstanding > 0 ? round(($b['amount'] / $totalOutstanding) * 100, 1) : 0;
        }

        return [
            'buckets' => $list,
            'total_outstanding' => $totalOutstanding,
            'total_invoices_count' => $totalCount,
        ];
    }

    /**
     * Operational Orders & Shipment Fulfillment Status via SQL GROUP BY status
     */
    public function getOperationalStatus(int $tenantId): array
    {
        $orderCounts = [
            'PENDING' => 0,
            'IN_PRODUCTION' => 0,
            'READY' => 0,
            'COMPLETED' => 0,
        ];

        $totalOrders = 0;
        $orderRows = DB::table('sales_orders')
            ->where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) AS cnt')
            ->groupBy('status')
            ->get();

        foreach ($orderRows as $row) {
            $cnt = (int) $row->cnt;
            $totalOrders += $cnt;
            $st = strtoupper($row->status ?? 'PENDING');
            if (in_array($st, ['PENDING', 'DRAFT', 'CREATED'], true)) {
                $orderCounts['PENDING'] += $cnt;
            } elseif (in_array($st, ['CONFIRMED', 'IN_PRODUCTION', 'PARTIALLY_DISPATCHED', 'PARTIAL'], true)) {
                $orderCounts['IN_PRODUCTION'] += $cnt;
            } elseif (in_array($st, ['READY', 'READY_FOR_DISPATCH'], true)) {
                $orderCounts['READY'] += $cnt;
            } else {
                $orderCounts['COMPLETED'] += $cnt;
            }
        }

        $shipmentCounts = [
            'PENDING_DISPATCH' => 0,
            'IN_TRANSIT' => 0,
            'DELIVERED' => 0,
            'DELAYED' => 0,
        ];

        $totalShipments = 0;
        $shpRows = DB::table('commercial_shipments')
            ->where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) AS cnt')
            ->groupBy('status')
            ->get();

        foreach ($shpRows as $row) {
            $cnt = (int) $row->cnt;
            $totalShipments += $cnt;
            $st = strtoupper($row->status ?? 'PENDING');
            if (in_array($st, ['PENDING', 'PENDING_DISPATCH', 'PLANNED'], true)) {
                $shipmentCounts['PENDING_DISPATCH'] += $cnt;
            } elseif (in_array($st, ['DISPATCHED', 'IN_TRANSIT', 'OUT_FOR_DELIVERY'], true)) {
                $shipmentCounts['IN_TRANSIT'] += $cnt;
            } elseif (in_array($st, ['DELIVERED', 'COMPLETED', 'RECEIVED'], true)) {
                $shipmentCounts['DELIVERED'] += $cnt;
            } else {
                $shipmentCounts['DELAYED'] += $cnt;
            }
        }

        return [
            'orders' => $orderCounts,
            'shipments' => $shipmentCounts,
            'total_orders' => $totalOrders,
            'total_shipments' => $totalShipments,
        ];
    }

    /**
     * Populate filter dropdown options using SQL DISTINCT FYs
     */
    public function getFilterOptions(int $tenantId): array
    {
        $now = Carbon::now();
        $currStartYear = ($now->month >= 4) ? $now->year : $now->year - 1;
        $years = [$currStartYear, $currStartYear - 1];

        $yrExpr = $this->yearExpr('invoice_date');
        $moExpr = $this->monthExpr('invoice_date');
        $fyStartExpr = "(CASE WHEN {$moExpr} >= 4 THEN {$yrExpr} ELSE ({$yrExpr} - 1) END)";

        $distinctFyYears = DB::table('invoices')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('invoice_date')
            ->selectRaw("DISTINCT {$fyStartExpr} AS fy_start_year")
            ->pluck('fy_start_year');

        foreach ($distinctFyYears as $sy) {
            $syInt = (int) $sy;
            if ($syInt > 0 && ! in_array($syInt, $years, true)) {
                $years[] = $syInt;
            }
        }
        rsort($years);

        $fyList = [];
        foreach ($years as $y) {
            $key = $y.'-'.substr((string) ($y + 1), 2);
            $fyList[] = [
                'key' => $key,
                'label' => 'FY '.$key,
            ];
        }

        $customers = Customer::where('tenant_id', $tenantId)
            ->orderBy('company_name')
            ->get(['id', 'company_name'])
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->company_name])
            ->toArray();

        $products = Product::where('tenant_id', $tenantId)
            ->orderBy('product_name')
            ->get(['id', 'product_name'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->product_name])
            ->toArray();

        return [
            'financial_years' => $fyList,
            'current_fy' => $this->getCurrentFY(),
            'customers' => $customers,
            'products' => $products,
        ];
    }

    /**
     * Helper to apply common invoice filters
     */
    protected function applyInvoiceFilters($query, array $dateRange, array $filters): void
    {
        if ($dateRange['start'] && $dateRange['end']) {
            $query->whereBetween('invoice_date', [$dateRange['start'], $dateRange['end']]);
        }

        if (! empty($filters['customer_id']) && $filters['customer_id'] !== 'all') {
            $query->where('customer_id', $filters['customer_id']);
        }

        if (! empty($filters['product_id']) && $filters['product_id'] !== 'all') {
            $query->whereHas('items', function ($q) use ($filters) {
                $q->where('product_id', $filters['product_id']);
            });
        }
    }
}
