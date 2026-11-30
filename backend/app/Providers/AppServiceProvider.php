<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;

use App\Observers\CatalogObserver;
use App\Observers\NotificationObserver;
use App\Observers\SupplierObserver;

// Models to observe
use App\Models\{
    Brand,
    CarModel,
    CarBody,
    Gearbox,
    Iva,
    Fuel,
    State,
    GuarantyType,
    InsuranceType,
    Currency,
    PaymentType,
    AgreementType,
    ClientType,
    Identification,
    Advance,
    CommissionType,
    DocumentType,
    Supplier,
    Invoice,
    Client,
    Notification,
    Country,
    Plan
};

use Spatie\Permission\Models\Permission;
use App\Models\Role; // Model events only fire for the class the app actually uses

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        // Register catalog observers for cache invalidation
        Brand::observe(CatalogObserver::class);
        CarModel::observe(CatalogObserver::class);
        CarBody::observe(CatalogObserver::class);
        Gearbox::observe(CatalogObserver::class);
        Iva::observe(CatalogObserver::class);
        Fuel::observe(CatalogObserver::class);
        State::observe(CatalogObserver::class);
        GuarantyType::observe(CatalogObserver::class);
        InsuranceType::observe(CatalogObserver::class);
        Currency::observe(CatalogObserver::class);
        PaymentType::observe(CatalogObserver::class);
        AgreementType::observe(CatalogObserver::class);
        ClientType::observe(CatalogObserver::class);
        Identification::observe(CatalogObserver::class);
        Advance::observe(CatalogObserver::class);
        CommissionType::observe(CatalogObserver::class);
        DocumentType::observe(CatalogObserver::class);
        Supplier::observe(CatalogObserver::class);
        Supplier::observe(SupplierObserver::class);
        Invoice::observe(CatalogObserver::class);
        Client::observe(CatalogObserver::class);
        Notification::observe(NotificationObserver::class);
        Permission::observe(CatalogObserver::class);
        Role::observe(CatalogObserver::class);
        Country::observe(CatalogObserver::class);
        Plan::observe(CatalogObserver::class);
    }
}
