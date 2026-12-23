<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Notification;
use App\Models\ReorderOpportunity;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

class ReorderOpportunityService
{
    public const DEFAULT_THRESHOLD_PCT = 90.0;

    /**
     * Resolve the configured reorder alert threshold percentage for a tenant (bounded 1-100).
     */
    public function getThresholdPercent(Tenant $tenant): float
    {
        $settings = is_array($tenant->settings) ? $tenant->settings : [];
        $raw = $settings['reorder_alert_threshold_pct'] ?? self::DEFAULT_THRESHOLD_PCT;

        if ($raw === '' || $raw === null || ! is_numeric($raw)) {
            return self::DEFAULT_THRESHOLD_PCT;
        }

        $value = (float) $raw;

        return round(max(1.0, min(100.0, $value)), 2);
    }

    /**
     * Evaluate all confirmed non-cancelled orders across a tenant and return active/updated opportunities.
     *
     * @return Collection<int, ReorderOpportunity>
     */
    public function evaluateTenant(Tenant $tenant): Collection
    {
        return TenantManager::runAsTenant($tenant, function (Tenant $activeTenant): Collection {
            $orders = SalesOrder::with([
                'customer',
                'items.product',
                'items.shipmentItems.shipment',
            ])
                ->whereNotIn('status', ['CANCELLED', 'REJECTED', 'DRAFT'])
                ->orderBy('id')
                ->get();

            return $this->evaluateOrdersCollection($activeTenant, $orders);
        });
    }

    /**
     * Evaluate all confirmed non-cancelled orders for a single customer.
     *
     * @return Collection<int, ReorderOpportunity>
     */
    public function evaluateForCustomer(Customer $customer, ?Tenant $tenant = null): Collection
    {
        $resolvedTenant = $tenant ?? Tenant::find($customer->tenant_id);
        if (! $resolvedTenant) {
            return collect();
        }

        return TenantManager::runAsTenant($resolvedTenant, function (Tenant $activeTenant) use ($customer): Collection {
            $orders = SalesOrder::with([
                'customer',
                'items.product',
                'items.shipmentItems.shipment',
            ])
                ->where('customer_id', $customer->id)
                ->whereNotIn('status', ['CANCELLED', 'REJECTED', 'DRAFT'])
                ->orderBy('id')
                ->get();

            return $this->evaluateOrdersCollection($activeTenant, $orders);
        });
    }

    /**
     * Evaluate a single sales order and its product lines.
     *
     * @return Collection<int, ReorderOpportunity>
     */
    public function evaluateForOrder(SalesOrder $order, ?Tenant $tenant = null): Collection
    {
        $resolvedTenant = $tenant ?? Tenant::find($order->tenant_id);
        if (! $resolvedTenant) {
            return collect();
        }

        return TenantManager::runAsTenant($resolvedTenant, function (Tenant $activeTenant) use ($order): Collection {
            $freshOrder = SalesOrder::with([
                'customer',
                'items.product',
                'items.shipmentItems.shipment',
            ])->find($order->id);

            if (! $freshOrder) {
                return collect();
            }

            if (in_array(strtoupper((string) $freshOrder->status), ['CANCELLED', 'REJECTED', 'DRAFT'], true)) {
                ReorderOpportunity::where('sales_order_id', $freshOrder->id)
                    ->where('status', ReorderOpportunity::STATUS_OPEN)
                    ->update(['status' => ReorderOpportunity::STATUS_DISMISSED]);

                return collect();
            }

            return $this->evaluateOrdersCollection($activeTenant, collect([$freshOrder]));
        });
    }

    /**
     * @param  Collection<int, SalesOrder>  $orders
     * @return Collection<int, ReorderOpportunity>
     */
    protected function evaluateOrdersCollection(Tenant $tenant, Collection $orders): Collection
    {
        $thresholdPct = $this->getThresholdPercent($tenant);
        $currency = $tenant->currency_code ?: 'INR';
        $triggered = collect();

        foreach ($orders as $order) {
            $customer = $order->customer;
            if (! $customer) {
                continue;
            }

            $itemsByProduct = $order->items
                ->filter(fn (SalesOrderItem $item): bool => ! empty($item->product_id))
                ->groupBy('product_id');

            foreach ($itemsByProduct as $productId => $productItems) {
                /** @var SalesOrderItem $latestItem */
                $latestItem = $productItems->last();
                $product = $latestItem->product;
                if (! $product) {
                    continue;
                }

                $orderedQty = round((float) $productItems->sum(fn (SalesOrderItem $it): float => (float) $it->order_qty), 2);
                $suppliedQty = round((float) $productItems->sum(fn (SalesOrderItem $it): float => $this->resolveSuppliedQuantity($it)), 2);
                $remainingQty = max(0.0, round($orderedQty - $suppliedQty, 2));
                $fulfillmentPct = $orderedQty > 0 ? round(($suppliedQty / $orderedQty) * 100, 2) : 0.0;

                $dedupKey = $this->buildOpportunityDedupKey($tenant->id, $customer->id, (int) $productId, $order->id);

                if ($orderedQty <= 0 || $remainingQty <= 0 || $fulfillmentPct < $thresholdPct) {
                    $existing = ReorderOpportunity::where('tenant_id', $tenant->id)
                        ->where('dedup_key', $dedupKey)
                        ->first();

                    if ($existing && $existing->status === ReorderOpportunity::STATUS_OPEN) {
                        $existing->update([
                            'ordered_qty' => $orderedQty,
                            'supplied_qty' => $suppliedQty,
                            'remaining_qty' => $remainingQty,
                            'fulfillment_pct' => min(100.0, $fulfillmentPct),
                            'threshold_pct' => $thresholdPct,
                            'status' => $remainingQty <= 0
                                ? ReorderOpportunity::STATUS_FULFILLED
                                : ReorderOpportunity::STATUS_OPEN,
                        ]);
                    }

                    continue;
                }

                $assignedUserId = $order->salesperson_id ?? $customer->salesperson_id;
                $unitPrice = round((float) ($latestItem->rate ?? $product->standard_rate ?? 0), 2);
                $unit = $product->uom ?: 'KG';

                $opportunity = DB::transaction(function () use (
                    $tenant,
                    $customer,
                    $product,
                    $order,
                    $assignedUserId,
                    $orderedQty,
                    $suppliedQty,
                    $remainingQty,
                    $fulfillmentPct,
                    $thresholdPct,
                    $unitPrice,
                    $currency,
                    $unit,
                    $dedupKey
                ): ReorderOpportunity {
                    $existing = ReorderOpportunity::where('tenant_id', $tenant->id)
                        ->where('dedup_key', $dedupKey)
                        ->first();

                    $nextStatus = $existing && $existing->status === ReorderOpportunity::STATUS_DISMISSED
                        ? ReorderOpportunity::STATUS_DISMISSED
                        : ReorderOpportunity::STATUS_OPEN;

                    $opportunity = ReorderOpportunity::updateOrCreate(
                        [
                            'tenant_id' => $tenant->id,
                            'dedup_key' => $dedupKey,
                        ],
                        [
                            'customer_id' => $customer->id,
                            'product_id' => $product->id,
                            'sales_order_id' => $order->id,
                            'assigned_user_id' => $assignedUserId,
                            'ordered_qty' => $orderedQty,
                            'supplied_qty' => $suppliedQty,
                            'remaining_qty' => $remainingQty,
                            'fulfillment_pct' => min(100.0, $fulfillmentPct),
                            'threshold_pct' => $thresholdPct,
                            'unit_price' => $unitPrice,
                            'currency' => $currency,
                            'unit' => $unit,
                            'status' => $nextStatus,
                        ]
                    );

                    if ($opportunity->status === ReorderOpportunity::STATUS_OPEN) {
                        $notified = $this->dispatchNotifications($tenant, $opportunity, $customer, $product, $order);
                        if ($notified && $opportunity->last_notified_at === null) {
                            $opportunity->forceFill(['last_notified_at' => now()])->save();
                        }
                    }

                    return $opportunity;
                });

                $triggered->push($opportunity);
            }
        }

        return $triggered;
    }

    /**
     * Resolve supplied quantity exclusively from linked non-cancelled CommercialShipmentItem rows,
     * falling back to SalesOrderItem::shipped_qty only when no shipment items exist.
     */
    protected function resolveSuppliedQuantity(SalesOrderItem $item): float
    {
        $shipmentItems = $item->relationLoaded('shipmentItems')
            ? $item->shipmentItems
            : $item->shipmentItems()->with('shipment')->get();

        $activeShipmentItems = $shipmentItems->filter(function ($shipmentItem): bool {
            $shipmentStatus = strtoupper((string) ($shipmentItem->shipment?->status ?? ''));

            return $shipmentStatus !== 'CANCELLED';
        });

        if ($activeShipmentItems->isNotEmpty()) {
            return (float) $activeShipmentItems->sum('quantity');
        }

        return (float) ($item->dispatched_qty ?? $item->shipped_qty ?? 0);
    }

    protected function buildOpportunityDedupKey(int $tenantId, int $customerId, int $productId, int $orderId): string
    {
        return "reorder:t{$tenantId}:c{$customerId}:p{$productId}:o{$orderId}";
    }

    protected function dispatchNotifications(
        Tenant $tenant,
        ReorderOpportunity $opportunity,
        Customer $customer,
        $product,
        SalesOrder $order
    ): bool {
        $recipientIds = $this->resolveRecipientUserIds($tenant, $opportunity->assigned_user_id);
        $actionUrl = Route::has('customers.show') ? route('customers.show', $customer) : null;

        $orderedFmt = number_format((float) $opportunity->ordered_qty, 2);
        $suppliedFmt = number_format((float) $opportunity->supplied_qty, 2);
        $remainingFmt = number_format((float) $opportunity->remaining_qty, 2);
        $fulfillmentFmt = number_format((float) $opportunity->fulfillment_pct, 1);
        $thresholdFmt = number_format((float) $opportunity->threshold_pct, 0);
        $priceFmt = number_format((float) $opportunity->unit_price, 2);

        $title = "Reorder Opportunity: {$customer->company_name} ({$product->product_name})";
        $message = "{$customer->company_name} has reached {$fulfillmentFmt}% fulfillment (threshold {$thresholdFmt}%) on order {$order->order_number} for {$product->product_name}. Ordered: {$orderedFmt} {$opportunity->unit}, Supplied: {$suppliedFmt} {$opportunity->unit}, Remaining: {$remainingFmt} {$opportunity->unit}. Latest confirmed price: {$opportunity->currency} {$priceFmt}/{$opportunity->unit}.";

        $metadata = [
            'reorder_opportunity_id' => $opportunity->id,
            'customer_id' => $customer->id,
            'customer_public_id' => $customer->public_id,
            'customer_name' => $customer->company_name,
            'product_id' => $product->id,
            'product_public_id' => $product->public_id,
            'product_name' => $product->product_name,
            'sales_order_id' => $order->id,
            'sales_order_public_id' => $order->public_id,
            'order_number' => $order->order_number,
            'ordered_qty' => (float) $opportunity->ordered_qty,
            'supplied_qty' => (float) $opportunity->supplied_qty,
            'remaining_qty' => (float) $opportunity->remaining_qty,
            'fulfillment_pct' => (float) $opportunity->fulfillment_pct,
            'threshold_pct' => (float) $opportunity->threshold_pct,
            'unit_price' => (float) $opportunity->unit_price,
            'currency' => $opportunity->currency,
            'unit' => $opportunity->unit,
        ];

        $createdAny = false;

        foreach ($recipientIds as $recipientId) {
            $notifDedupKey = "reorder_notif:t{$tenant->id}:u".($recipientId ?? 'admin').":c{$customer->id}:p{$product->id}:o{$order->id}";

            $existingQuery = Notification::where('tenant_id', $tenant->id)
                ->where('dedup_key', $notifDedupKey);

            if ($recipientId === null) {
                $existingQuery->whereNull('user_id');
            } else {
                $existingQuery->where('user_id', $recipientId);
            }

            if ($existingQuery->exists()) {
                continue;
            }

            Notification::create([
                'tenant_id' => $tenant->id,
                'user_id' => $recipientId,
                'category' => 'REORDER_OPPORTUNITY',
                'title' => $title,
                'message' => $message,
                'priority' => 'HIGH',
                'read' => false,
                'entity_type' => 'ReorderOpportunity',
                'entity_id' => $opportunity->id,
                'dedup_key' => $notifDedupKey,
                'action_url' => $actionUrl,
                'metadata' => $metadata,
            ]);

            $createdAny = true;
        }

        return $createdAny;
    }

    /**
     * @return array<int, int|null>
     */
    protected function resolveRecipientUserIds(Tenant $tenant, ?int $assignedUserId): array
    {
        if ($assignedUserId !== null) {
            $assignedExists = User::where('id', $assignedUserId)
                ->where('tenant_id', $tenant->id)
                ->where('is_active', true)
                ->exists();

            if ($assignedExists) {
                return [$assignedUserId];
            }
        }

        $adminIds = User::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $user): bool => $user->isAdmin())
            ->pluck('id')
            ->values()
            ->all();

        if (! empty($adminIds)) {
            return $adminIds;
        }

        return [null];
    }
}
