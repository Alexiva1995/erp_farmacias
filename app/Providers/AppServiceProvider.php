<?php

namespace App\Providers;

use App\Contracts\AutoOrder;
use App\Contracts\Client;
use App\Contracts\Company;
use App\Contracts\Doctor;
use App\Contracts\Laboratory;
use App\Contracts\Lottery;
use App\Contracts\PurchaseOrder;
use App\Contracts\Role;
use App\Contracts\SocialBenefit;
use App\Contracts\Specialty;
use App\Contracts\Transaction;
use App\Contracts\Location as LocationContract;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\LaboratoryController;
use App\Http\Controllers\Api\LotteryController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\ResignationController;
use App\Http\Controllers\Api\PayslipController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\Api\SocialBenefitController;
use App\Http\Controllers\Api\SpecialtyController;
use App\Http\Controllers\Api\LocationController;
use App\Models\Payslip;
use App\Services\ClientServices;
use App\Services\CompanyServices;
use App\Services\DoctorServices;
use App\Services\LaboratoryServices;
use App\Services\LotteryServices;
use App\Services\ResignationServices;
use App\Contracts\Resignation;
use App\Contracts\ExchangeRate;
use App\Contracts\ExpenseCategory;
use App\Contracts\Expenses;
use App\Contracts\Order;
use App\Contracts\Product;
use App\Contracts\ProductSupplier;
use App\Contracts\Profitability;
use App\Contracts\User;
use App\Http\Controllers\Api\ExchangeRateController;
use App\Http\Controllers\Api\ExpenseCategoryController;
use App\Http\Controllers\Api\ExpensesController;
use App\Http\Controllers\Api\InventoryStockController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProfitabilityController;
use App\Http\Controllers\Api\SupplierIaAssistantReportController;
use App\Http\Controllers\Api\SuppliersIaOrderAssistantController;
use App\Http\Controllers\Api\UserController;
use App\Services\AutoOrderServices;
use App\Services\ExchangeRateServices;
use App\Services\ExpenseCategoryServices;
use App\Services\UserServices;
use App\Services\ExpensesServices;
use App\Services\OrderServices;
use App\Services\ProductServices;
use App\Services\ProductSupplierServices;
use App\Services\ProfitabilityServices;
use App\Services\PurchaseOrderServices;
use App\Services\RoleServices;
use App\Services\PayslipServices;
use App\Services\SocialBenefitServices;
use App\Services\SpecialtyServices;
use App\Services\TransactionServices;
use App\Services\LocationServices;
use App\Contracts\Accounting\BalanceRepositoryInterface;
use App\Repositories\Accounting\BalanceRepository;
use App\Contracts\Repositories\SupplierRepositoryInterface;
use App\Repositories\Eloquent\SupplierRepository;
use App\Repositories\Eloquent\LocationRepository;
use App\Http\Controllers\Api\Accounting\BalanceController;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->when(\App\Http\Controllers\Api\ProductFailureController::class)
            ->needs(\App\Contracts\ProductFailure::class)
            ->give(\App\Services\ProductFailureServices::class);

        $this->app->when(ProfitabilityController::class)
            ->needs(Profitability::class)
            ->give(ProfitabilityServices::class);

        $this->app->when(ExchangeRateController::class)
            ->needs(ExchangeRate::class)
            ->give(ExchangeRateServices::class);
        $this->app->when(ClientController::class)
            ->needs(Client::class)
            ->give(ClientServices::class);

        $this->app->when(OrderController::class)
            ->needs(Client::class)
            ->give(ClientServices::class);

        $this->app->when(CompanyController::class)
            ->needs(Company::class)
            ->give(CompanyServices::class);

        $this->app->when(CompanyController::class)
            ->needs(Client::class)
            ->give(ClientServices::class);



        $this->app->when(OrderController::class)
            ->needs(Order::class)
            ->give(OrderServices::class);

        $this->app->when(SuppliersIaOrderAssistantController::class)
            ->needs(Product::class)
            ->give(ProductServices::class);

        $this->app->when(SuppliersIaOrderAssistantController::class)
            ->needs(ProductSupplier::class)
            ->give(ProductSupplierServices::class);

        $this->app->when(SuppliersIaOrderAssistantController::class)
            ->needs(AutoOrder::class)
            ->give(AutoOrderServices::class);

        $this->app->when(PurchaseOrderController::class)
            ->needs(PurchaseOrder::class)
            ->give(PurchaseOrderServices::class);

        $this->app->bind(
            \App\Contracts\Tenancy\BranchManagementServiceInterface::class,
            \App\Services\Tenancy\BranchManagementService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasSubscriptionRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasSubscriptionRepository::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasSubscriptionServiceInterface::class,
            \App\Services\Tenancy\SaasSubscriptionService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasSellerRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasSellerRepository::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasSellerServiceInterface::class,
            \App\Services\Tenancy\SaasSellerService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasSellerCommissionRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasSellerCommissionRepository::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasSellerCommissionServiceInterface::class,
            \App\Services\Tenancy\SaasSellerCommissionService::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasSellerPayoutServiceInterface::class,
            \App\Services\Tenancy\SaasSellerPayoutService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasInvoiceRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasInvoiceRepository::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasInvoiceServiceInterface::class,
            \App\Services\Tenancy\SaasInvoiceService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasLeadRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasLeadRepository::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasLeadServiceInterface::class,
            \App\Services\Tenancy\SaasLeadService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasRoadmapRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasRoadmapRepository::class
        );
        $this->app->bind(
            \App\Contracts\Tenancy\SaasRoadmapServiceInterface::class,
            \App\Services\Tenancy\SaasRoadmapService::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasGrowthRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasGrowthRepository::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasMetaAdMetricRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasMetaAdMetricRepository::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasMetaIntegrationRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasMetaIntegrationRepository::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasGoogleMapsIntegrationRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasGoogleMapsIntegrationRepository::class
        );
        $this->app->bind(
            \App\Contracts\Repositories\SaasVisitRouteRepositoryInterface::class,
            \App\Repositories\Eloquent\SaasVisitRouteRepository::class
        );
        $this->app->bind(PurchaseOrder::class, PurchaseOrderServices::class);
        $this->app->bind(
            \App\Contracts\Suppliers\PurchaseOrderByLaboratoryServiceInterface::class,
            \App\Services\Suppliers\PurchaseOrderByLaboratoryService::class
        );

        $this->app->when(SupplierIaAssistantReportController::class)
            ->needs(Product::class)
            ->give(ProductServices::class);

        $this->app->when(\App\Services\Reports\IaAssistantReportService::class)
            ->needs(Product::class)
            ->give(ProductServices::class);

        $this->app->when(\App\Services\Reports\IaAssistantReportService::class)
            ->needs(ProductSupplier::class)
            ->give(ProductSupplierServices::class);

        $this->app->when(UserController::class)
            ->needs(User::class)
            ->give(UserServices::class);

        $this->app->when(InventoryStockController::class)
            ->needs(Product::class)
            ->give(ProductServices::class);

        $this->app->when(\App\Services\InventoryStockService::class)
            ->needs(Product::class)
            ->give(ProductServices::class);

        $this->app->when(TransactionController::class)
            ->needs(Transaction::class)
            ->give(TransactionServices::class);

        $this->app->when(RoleController::class)
            ->needs(Role::class)
            ->give(RoleServices::class);

        $this->app->when(ResignationController::class)
            ->needs(Resignation::class)
            ->give(ResignationServices::class);

        $this->app->when(PayslipController::class)
            ->needs(Payslip::class)
            ->give(PayslipServices::class);

        $this->app->when(SocialBenefitController::class)
            ->needs(SocialBenefit::class)
            ->give(SocialBenefitServices::class);

        $this->app->bind(Doctor::class, DoctorServices::class);
        $this->app->bind(Specialty::class, SpecialtyServices::class);
        $this->app->bind(Transaction::class, TransactionServices::class);
        $this->app->bind(Lottery::class, LotteryServices::class);

        $this->app->bind(
            BalanceRepositoryInterface::class,
            BalanceRepository::class
        );

        $this->app->bind(
            SupplierRepositoryInterface::class,
            SupplierRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\MarketOpportunityRepositoryInterface::class,
            \App\Repositories\MarketOpportunityRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\AbcReportRepositoryInterface::class,
            \App\Repositories\AbcReportRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\InventorySnapshotRepositoryInterface::class,
            \App\Repositories\InventorySnapshotRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\SkuReportRepositoryInterface::class,
            \App\Repositories\SkuReportRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\ProductMasterReportRepositoryInterface::class,
            \App\Repositories\ProductMasterReportRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\ExpiryReportRepositoryInterface::class,
            \App\Repositories\ExpiryReportRepository::class
        );

        // Reporte de Devoluciones a Proveedores (canje preventivo 90 días)
        $this->app->bind(
            \App\Contracts\Repositories\SupplierReturnsRepositoryInterface::class,
            \App\Repositories\SupplierReturnsRepository::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\SupplierAuditServiceInterface::class,
            \App\Services\Suppliers\SupplierAuditService::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\GeneralSettingRepositoryInterface::class,
            \App\Repositories\Eloquent\GeneralSettingRepository::class
        );

        $this->app->bind(
            \App\Contracts\VerticalPresetServiceInterface::class,
            \App\Services\Configuration\VerticalPresetService::class
        );

        $this->app->bind(
            \App\Contracts\ModifierGroupServiceInterface::class,
            \App\Services\Restaurant\ModifierGroupService::class
        );

        $this->app->bind(
            \App\Contracts\DiningFloorServiceInterface::class,
            \App\Services\Restaurant\DiningFloorService::class
        );

        $this->app->bind(
            \App\Contracts\PreBillServiceInterface::class,
            \App\Services\Restaurant\PreBillService::class
        );

        $this->app->bind(
            \App\Contracts\SplitCheckServiceInterface::class,
            \App\Services\Restaurant\SplitCheckService::class
        );

        $this->app->bind(
            \App\Contracts\ProductionOrderServiceInterface::class,
            \App\Services\Restaurant\ProductionOrderService::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\KitchenWasteRepositoryInterface::class,
            \App\Repositories\KitchenWasteRepository::class
        );

        $this->app->bind(
            \App\Contracts\KitchenWasteServiceInterface::class,
            \App\Services\Restaurant\KitchenWasteService::class
        );

        $this->app->bind(
            \App\Contracts\QrTableOrderServiceInterface::class,
            \App\Services\Restaurant\QrTableOrderService::class
        );

        $this->app->bind(
            \App\Contracts\DiningReservationServiceInterface::class,
            \App\Services\Restaurant\DiningReservationService::class
        );

        $this->app->bind(
            \App\Contracts\RestaurantSimulatorServiceInterface::class,
            \App\Services\Restaurant\RestaurantLiveSimulatorService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\SupplierFinancialSyncServiceInterface::class,
            \App\Services\Suppliers\SupplierFinancialSyncService::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\ZoomProductRepositoryInterface::class,
            \App\Repositories\ZoomProductRepository::class
        );

        $this->app->bind(
            \App\Contracts\Zoom\ZoomServiceInterface::class,
            \App\Services\Zoom\ZoomService::class
        );

        $this->app->bind(LocationContract::class, LocationRepository::class);



        $this->app->bind(
            \App\Contracts\CustomerAnalytics::class,
            \App\Repositories\Bi\CustomerAnalyticsRepository::class
        );

        $this->app->bind(
            \App\Contracts\EmployeeAnalytics::class,
            \App\Repositories\Bi\EmployeeAnalyticsRepository::class
        );

        $this->app->bind(Expenses::class, ExpensesServices::class);
        $this->app->bind(ExpenseCategory::class, ExpenseCategoryServices::class);
        $this->app->bind(\App\Contracts\FixedExpenses::class, \App\Services\FixedExpenseService::class);


        $this->app->bind(
            \App\Contracts\ProductVariantRepositoryInterface::class,
            \App\Repositories\EloquentProductVariantRepository::class
        );

        $this->app->bind(
            \App\Contracts\Fiscal\FiscalCommandRepositoryInterface::class,
            \App\Repositories\Fiscal\FiscalCommandRepository::class
        );

        $this->app->bind(
            \App\Contracts\Fiscal\FactoryFiscalServiceInterface::class,
            \App\Services\Fiscal\FactoryFiscalService::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\GeneralPromotionRepositoryInterface::class,
            \App\Repositories\GeneralPromotionRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\IndividualOfferRepositoryInterface::class,
            \App\Repositories\IndividualOfferRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\CategoryOfferRepositoryInterface::class,
            \App\Repositories\CategoryOfferRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\ProductPackRepositoryInterface::class,
            \App\Repositories\ProductPackRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\CompanyOfferRepositoryInterface::class,
            \App\Repositories\CompanyOfferRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\DoctorOfferRepositoryInterface::class,
            \App\Repositories\DoctorOfferRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\PrescriptionOfferRepositoryInterface::class,
            \App\Repositories\PrescriptionOfferRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\ExpirationOfferRepositoryInterface::class,
            \App\Repositories\ExpirationOfferRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\FinancialStatementRepositoryInterface::class,
            \App\Repositories\FinancialStatementRepository::class
        );

        $this->app->bind(
            \App\Contracts\AutoReplenishmentRepositoryInterface::class,
            \App\Repositories\AutoReplenishmentRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\InvoiceReturnRepositoryInterface::class,
            \App\Repositories\InvoiceReturnRepository::class
        );

        $this->app->bind(
            \App\Contracts\Repositories\TelegramCommandRepositoryInterface::class,
            \App\Repositories\Eloquent\TelegramCommandRepository::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DronenaScraperServiceInterface::class,
            \App\Services\Suppliers\DronenaScraperService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DrocercaScraperServiceInterface::class,
            \App\Services\Suppliers\DrocercaScraperService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DrocercaFtpServiceInterface::class,
            \App\Services\Suppliers\DrocercaFtpService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DronenaEdiServiceInterface::class,
            \App\Services\Suppliers\DronenaEdiService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DronenaApiServiceInterface::class,
            \App\Services\Suppliers\DronenaApiService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\VitalclinicFtpServiceInterface::class,
            \App\Services\Suppliers\VitalclinicFtpService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\MafartaScraperServiceInterface::class,
            \App\Services\Suppliers\MafartaScraperService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\MarfartaPcCorreoServiceInterface::class,
            \App\Services\Suppliers\MarfartaPcCorreoService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\CristmedicalsScraperServiceInterface::class,
            \App\Services\Suppliers\CristmedicalsScraperService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\CristmedicalsApiServiceInterface::class,
            \App\Services\Suppliers\CristmedicalsApiService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DromegaScraperServiceInterface::class,
            \App\Services\Suppliers\DromegaScraperService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DromegaFtpServiceInterface::class,
            \App\Services\Suppliers\DromegaFtpService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\ContinentalFtpServiceInterface::class,
            \App\Services\Suppliers\ContinentalFtpService::class
        );

        $this->app->bind(
            \App\Contracts\Suppliers\DrosymcaScraperServiceInterface::class,
            \App\Services\Suppliers\DrosymcaScraperService::class
        );

        $this->app->bind(
            \App\Contracts\ReceiptOcrServiceInterface::class,
            \App\Services\ReceiptOcrService::class
        );


        $this->app->bind(
            \App\Contracts\Repositories\FiscalZReportRepositoryInterface::class,
            \App\Repositories\Eloquent\FiscalZReportRepository::class
        );

        $this->app->bind(
            \App\Contracts\FiscalContributionContract::class,
            \App\Repositories\FiscalContributionRepository::class
        );

        $this->app->bind(
            \App\Contracts\KitchenStationServiceInterface::class,
            \App\Services\Restaurant\KitchenStationService::class
        );

        $this->app->bind(
            \App\Contracts\KdsServiceInterface::class,
            \App\Services\Restaurant\KdsService::class
        );

        $this->app->when(LocationController::class)
            ->needs(LocationContract::class)
            ->give(LocationRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Product::class, \App\Policies\ProductPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\ProductLot::class, \App\Policies\ProductLotPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\Tenant::class, \App\Policies\TenantPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasSeller::class, \App\Policies\SaasSellerPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasSubscription::class, \App\Policies\SaasSubscriptionPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasInvoice::class, \App\Policies\SaasInvoicePolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasSetting::class, \App\Policies\SaasSettingPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasLead::class, \App\Policies\SaasLeadPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasRoadmap::class, \App\Policies\SaasRoadmapPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasSalesScript::class, \App\Policies\SaasSalesScriptPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasRock::class, \App\Policies\SaasGrowthPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasMonthlySnapshot::class, \App\Policies\SaasGrowthPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasScorecardTarget::class, \App\Policies\SaasGrowthPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasMetaAdMetric::class, \App\Policies\SaasMetaAdMetricPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasMetaIntegration::class, \App\Policies\SaasMetaIntegrationPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasGoogleMapsIntegration::class, \App\Policies\SaasGoogleMapsIntegrationPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\App\Models\SaasVisitRoute::class, \App\Policies\SaasVisitRoutePolicy::class);

        // Forzar HTTPS en todas las URLs generadas por Laravel
        if ($this->app->environment('production') || str_starts_with(config('app.url'), 'https')) {
            URL::forceScheme('https');
        }

        // Configurar rate limiter para la API (1000 peticiones por minuto para TPV y uso intensivo)
        RateLimiter::for('api', function (\Illuminate\Http\Request $request) {
            return Limit::perMinute(1000)->by($request->user()?->id ?: $request->ip());
        });

        // Configurar rate limiter restrictivo para login (5 intentos por minuto por IP)
        RateLimiter::for('login', function (\Illuminate\Http\Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Compartir información institucional de la farmacia con todas las vistas Blade (PDFs, reportes, emails)
        \Illuminate\Support\Facades\View::composer('*', function ($view) {
            try {
                /** @var \App\Models\GeneralSetting|null $setting */
                $setting = \App\Models\GeneralSetting::first();
                $appName = $setting?->app_name ?: 'FARMACIA BARRIO SUCRE 2024, C.A.';
                $appRif = $setting?->app_rif ?: null;

                $logoPath = null;
                $logoBase64 = null;

                if (!empty($setting?->app_logo)) {
                    $rawLogo = $setting->app_logo;
                    $cleanPath = ltrim($rawLogo, '/');

                    if (str_starts_with($cleanPath, 'storage/')) {
                        $relativeStoragePath = substr($cleanPath, 8);
                        $candidatePath = storage_path('app/public/' . $relativeStoragePath);
                        if (file_exists($candidatePath)) {
                            $logoPath = $candidatePath;
                        }
                    }

                    if (!$logoPath && file_exists(public_path($cleanPath))) {
                        $logoPath = public_path($cleanPath);
                    }
                }

                if (!$logoPath && file_exists(public_path('images/logoDonative.png'))) {
                    $logoPath = public_path('images/logoDonative.png');
                }

                if ($logoPath && file_exists($logoPath)) {
                    $mime = mime_content_type($logoPath) ?: 'image/png';
                    $data = base64_encode(file_get_contents($logoPath));
                    $logoBase64 = 'data:' . $mime . ';base64,' . $data;
                }

                $signatureStampPath = null;
                $signatureStampBase64 = null;

                if (!empty($setting?->app_signature_stamp)) {
                    $rawSig = $setting->app_signature_stamp;
                    $cleanSigPath = ltrim($rawSig, '/');

                    if (str_starts_with($cleanSigPath, 'storage/')) {
                        $relativeSigPath = substr($cleanSigPath, 8);
                        $candidateSigPath = storage_path('app/public/' . $relativeSigPath);
                        if (file_exists($candidateSigPath)) {
                            $signatureStampPath = $candidateSigPath;
                        }
                    }

                    if (!$signatureStampPath && file_exists(public_path($cleanSigPath))) {
                        $signatureStampPath = public_path($cleanSigPath);
                    }
                }

                if ($signatureStampPath && file_exists($signatureStampPath)) {
                    $sigMime = mime_content_type($signatureStampPath) ?: 'image/png';
                    $sigData = base64_encode(file_get_contents($signatureStampPath));
                    $signatureStampBase64 = 'data:' . $sigMime . ';base64,' . $sigData;
                }

                $view->with([
                    'general_setting'             => $setting,
                    'global_company_name'         => $appName,
                    'global_company_rif'          => $appRif,
                    'global_logo_path'            => $logoPath,
                    'global_logo_base64'          => $logoBase64,
                    'global_signature_stamp_path' => $signatureStampPath,
                    'global_signature_stamp_base64' => $signatureStampBase64,
                ]);
            } catch (\Throwable $e) {
                // Silenciar en entornos de migración inicial o tests sin DB
            }
        });
    }
}
