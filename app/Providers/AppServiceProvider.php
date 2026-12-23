<?php

namespace App\Providers;

use App\Models\BusinessDocument;
use App\Models\CommercialShipment;
use App\Models\CreditDebitNote;
use App\Models\Customer;
use App\Models\FollowupTask;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\Notification;
use App\Models\Product;
use App\Models\ProductionBatch;
use App\Models\Quotation;
use App\Models\SalesOrder;
use App\Models\Sample;
use App\Models\Tenant;
use App\Models\Transporter;
use App\Models\Vendor;
use App\Policies\BusinessDocumentPolicy;
use App\Policies\CommercialShipmentPolicy;
use App\Policies\CreditDebitNotePolicy;
use App\Policies\CustomerPolicy;
use App\Policies\FollowupTaskPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\LeadPolicy;
use App\Policies\NotificationPolicy;
use App\Policies\ProductionBatchPolicy;
use App\Policies\ProductPolicy;
use App\Policies\QuotationPolicy;
use App\Policies\SalesOrderPolicy;
use App\Policies\SamplePolicy;
use App\Policies\TenantPolicy;
use App\Policies\TransporterPolicy;
use App\Policies\VendorPolicy;
use App\Services\ColorPaletteService;
use App\Services\TenantManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Symfony\Component\Mailer\Bridge\Mailtrap\Transport\MailtrapTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(SalesOrder::class, SalesOrderPolicy::class);
        Gate::policy(Quotation::class, QuotationPolicy::class);
        Gate::policy(Invoice::class, InvoicePolicy::class);
        Gate::policy(CreditDebitNote::class, CreditDebitNotePolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(CommercialShipment::class, CommercialShipmentPolicy::class);
        Gate::policy(Transporter::class, TransporterPolicy::class);
        Gate::policy(Vendor::class, VendorPolicy::class);
        Gate::policy(Sample::class, SamplePolicy::class);
        Gate::policy(Lead::class, LeadPolicy::class);
        Gate::policy(FollowupTask::class, FollowupTaskPolicy::class);
        Gate::policy(ProductionBatch::class, ProductionBatchPolicy::class);
        Gate::policy(BusinessDocument::class, BusinessDocumentPolicy::class);
        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Notification::class, NotificationPolicy::class);

        if (app()->environment('production') || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')) {
            URL::forceScheme('https');
        }
        Mail::extend('mailtrap', function ($config) {
            $factory = new MailtrapTransportFactory;

            $inboxId = config('services.mailtrap.inbox_id');
            $scheme = $inboxId ? 'mailtrap+sandbox' : 'mailtrap+api';
            $options = $inboxId ? ['inboxId' => $inboxId] : [];

            return $factory->create(new Dsn(
                $scheme,
                'default',
                config('services.mailtrap.secret'),
                null,
                null,
                $options
            ));
        });

        View::composer('*', function ($view) {
            static $cachedTenantId = -1;
            static $cachedThemeData = null;

            $currentTenant = TenantManager::getTenant();
            $tenantId = $currentTenant?->id;

            if ($cachedThemeData === null || $cachedTenantId !== $tenantId) {
                try {
                    $tenantTheme = $currentTenant?->settings['theme'] ?? null;
                    $primaryColor = $tenantTheme['primary_color'] ?? '#4f46e5';
                    $accentColor = $tenantTheme['accent_color'] ?? '#6366f1';
                    $brandShades = $tenantTheme['shades'] ?? ColorPaletteService::generateShades($primaryColor);

                    $cachedThemeData = [
                        'primaryColor' => $primaryColor,
                        'accentColor' => $accentColor,
                        'brandShades' => $brandShades,
                    ];
                    $cachedTenantId = $tenantId;
                } catch (\Throwable $e) {
                    $cachedThemeData = [
                        'primaryColor' => '#4f46e5',
                        'accentColor' => '#6366f1',
                        'brandShades' => ColorPaletteService::generateShades('#4f46e5'),
                    ];
                    $cachedTenantId = null;
                }
            }

            // Always resolve currentUser dynamically for the current request
            $currentUser = Auth::user();

            $view->with(array_merge($cachedThemeData, [
                'currentUser' => $currentUser,
                'currentTenant' => $currentTenant,
            ]));
        });

        View::composer('layouts.app', function ($view) {
            $currentUser = Auth::user();
            $currentTenant = TenantManager::getTenant();
            $unreadNotifications = collect();
            $unreadNotificationsCount = 0;

            if ($currentUser && $currentTenant) {
                try {
                    if (Schema::hasColumn('notifications', 'tenant_id')) {
                        $baseQuery = Notification::where('tenant_id', $currentTenant->id)
                            ->where('read', false)
                            ->where(function ($q) use ($currentUser) {
                                $q->where('user_id', $currentUser->id)
                                    ->orWhereNull('user_id');
                            });

                        $unreadNotificationsCount = (int) (clone $baseQuery)->count();
                        $unreadNotifications = $baseQuery->latest()->take(15)->get();
                    }
                } catch (\Throwable $e) {
                    $unreadNotifications = collect();
                    $unreadNotificationsCount = 0;
                }
            }

            $view->with([
                'unreadNotifications' => $unreadNotifications,
                'unreadNotificationsCount' => $unreadNotificationsCount,
            ]);
        });
    }
}
