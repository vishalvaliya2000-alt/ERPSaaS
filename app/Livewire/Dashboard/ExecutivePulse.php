<?php

namespace App\Livewire\Dashboard;

use App\Services\DashboardAnalyticsService;
use App\Services\TenantManager;
use Livewire\Component;

class ExecutivePulse extends Component
{
    public string $period = 'this_fy';

    public string $selectedFy = '';

    public string $selectedCustomer = 'all';

    public string $selectedProduct = 'all';

    /** @var array<string, mixed> */
    public array $initialAnalytics = [];

    public bool $hasFilterChanged = false;

    /** @var array<string, mixed>|null */
    private ?array $computedAnalytics = null;

    public function mount(DashboardAnalyticsService $service, array $initialAnalytics = []): void
    {
        $this->selectedFy = $initialAnalytics['date_range']['fy'] ?? $service->getCurrentFY();
        $this->initialAnalytics = $initialAnalytics;
    }

    private function broadcastAnalytics(DashboardAnalyticsService $service): void
    {
        $this->hasFilterChanged = true;
        $tenantId = TenantManager::getTenantId();
        $analytics = $service->getAllAnalytics($tenantId, [
            'period' => $this->period,
            'fy' => $this->selectedFy,
            'customer_id' => $this->selectedCustomer,
            'product_id' => $this->selectedProduct,
        ]);
        $this->computedAnalytics = $analytics;
        $this->initialAnalytics = $analytics;
        $this->dispatch('analytics-data-updated', analytics: $analytics);
        $this->dispatch('analytics-filter-changed', period: $this->period, fy: $this->selectedFy, customerId: $this->selectedCustomer, productId: $this->selectedProduct);
    }

    public function setPeriod(string $period, DashboardAnalyticsService $service): void
    {
        $this->period = $period;
        $this->broadcastAnalytics($service);
    }

    public function updatedSelectedFy(mixed $value, DashboardAnalyticsService $service): void
    {
        $this->broadcastAnalytics($service);
    }

    public function updatedSelectedCustomer(mixed $value, DashboardAnalyticsService $service): void
    {
        $this->broadcastAnalytics($service);
    }

    public function updatedSelectedProduct(mixed $value, DashboardAnalyticsService $service): void
    {
        $this->broadcastAnalytics($service);
    }

    public function resetFilters(DashboardAnalyticsService $service): void
    {
        $this->period = 'this_fy';
        $this->selectedFy = $service->getCurrentFY();
        $this->selectedCustomer = 'all';
        $this->selectedProduct = 'all';
        $this->broadcastAnalytics($service);
    }

    public function render(DashboardAnalyticsService $service)
    {
        if ($this->computedAnalytics !== null) {
            return view('livewire.dashboard.executive-pulse', [
                'analytics' => $this->computedAnalytics,
            ]);
        }

        if (! $this->hasFilterChanged && ! empty($this->initialAnalytics)) {
            return view('livewire.dashboard.executive-pulse', [
                'analytics' => $this->initialAnalytics,
            ]);
        }

        $tenantId = TenantManager::getTenantId();
        $filters = [
            'period' => $this->period,
            'fy' => $this->selectedFy,
            'customer_id' => $this->selectedCustomer,
            'product_id' => $this->selectedProduct,
        ];

        $analytics = $service->getAllAnalytics($tenantId, $filters);

        return view('livewire.dashboard.executive-pulse', [
            'analytics' => $analytics,
        ]);
    }
}
