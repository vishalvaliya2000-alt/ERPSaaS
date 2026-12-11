<?php

namespace App\Providers;

use App\Models\Customer;
use App\Models\Tenant;
use App\Policies\CustomerPolicy;
use App\Policies\TenantPolicy;
use App\Services\TenantManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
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
        Gate::policy(Tenant::class, TenantPolicy::class);

        if (app()->environment('production') || config('app.force_https')) {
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
            $currentTenant = TenantManager::getTenant();
            $tenantTheme = $currentTenant?->settings['theme'] ?? null;

            $view->with([
                'primaryColor' => $tenantTheme['primary_color'] ?? '#4f46e5',
                'accentColor' => $tenantTheme['accent_color'] ?? '#6366f1',
                'currentUser' => Auth::user(),
                'currentTenant' => $currentTenant,
            ]);
        });
    }
}
