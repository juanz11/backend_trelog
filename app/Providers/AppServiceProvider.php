<?php

namespace App\Providers;

use App\Models\Compartment;
use App\Models\Manifest;
use App\Models\Quote;
use App\Models\Shipment;
use App\Models\Station;
use App\Models\SupportTicket;
use App\Models\User;
use App\Observers\CompartmentObserver;
use App\Observers\ManifestObserver;
use App\Observers\ShipmentObserver;
use App\Observers\StationObserver;
use App\Policies\QuotePolicy;
use App\Policies\ShipmentPolicy;
use App\Policies\SupportTicketPolicy;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\Lockers\LockerGateway::class, fn () => match (config('lockers.driver')) {
            'http' => new \App\Services\Lockers\HttpLockerGateway(),
            default => new \App\Services\Lockers\NullLockerGateway(),
        });
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Quote::class, QuotePolicy::class);
        Gate::policy(Shipment::class, ShipmentPolicy::class);
        Gate::policy(SupportTicket::class, SupportTicketPolicy::class);
        Gate::policy(User::class, UserPolicy::class);

        Shipment::observe(ShipmentObserver::class);
        Compartment::observe(CompartmentObserver::class);
        Station::observe(StationObserver::class);
        Manifest::observe(ManifestObserver::class);
    }
}
