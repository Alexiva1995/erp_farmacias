<?php

use App\Http\Controllers\Api\CleaningActivityController;
use App\Http\Controllers\Api\SupplierAiMatchController;
use App\Http\Controllers\Api\AutoReplenishmentConfigController;

use App\Http\Controllers\Api\DonationController;
use App\Http\Controllers\Api\EmployeeCleaningActivityController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EmployeeLaboratoryController;
use App\Http\Controllers\Api\EmployeePerformanceController;
use App\Http\Controllers\Api\IslrController;
use App\Http\Controllers\Api\EmployeeProductController;
use App\Http\Controllers\Api\ResignationController;
use App\Http\Controllers\Api\FurnitureController;
use App\Http\Controllers\Api\GroupController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ChronicClientController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\ExchangeRateController;
use App\Http\Controllers\Api\InventoryCycleController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoiceReturnController;
use App\Http\Controllers\Api\LoanController;
use App\Http\Controllers\Api\LotController;
use App\Http\Controllers\Api\InventoryAdjustmentController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\TraceabilityController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Api\ProfitabilityController;
use App\Http\Controllers\Api\PayslipController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\PurchaseOrderDetailController;
use App\Http\Controllers\Api\SocialBenefitController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ResourceController;
use App\Http\Controllers\Api\ExpirationController;
use App\Http\Controllers\Api\LotteryController;
use App\Http\Controllers\Api\QuotationController;
use App\Http\Controllers\Api\MarketOpportunityController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupplierLaboratoryController;
use App\Http\Controllers\Api\FiscalController;
use App\Http\Controllers\Api\FiscalZReportController;
use App\Http\Controllers\Api\InventoryStockController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProcessAuditController;
use App\Http\Controllers\Api\PendingPaymentsController;
use App\Http\Controllers\Api\CasheaCreditController;
use App\Http\Controllers\Api\CreditsController;
use App\Http\Controllers\Api\ExpenseCategoryController;
use App\Http\Controllers\Api\ExpensesController;
use App\Http\Controllers\Api\FixedExpenseController;
use App\Http\Controllers\Api\SupplierIaAssistantReportController;
use App\Http\Controllers\Api\SuppliersIaOrderAssistantController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserPreferenceController;
use App\Http\Controllers\Api\ReturnsController;
use App\Http\Controllers\Api\IndividualOfferController;
use App\Http\Controllers\Api\CategoryOfferController;
use App\Http\Controllers\Api\CompanyOfferController;
use App\Http\Controllers\Api\DoctorOfferController;
use App\Http\Controllers\Api\ExpirationOfferController;
use App\Http\Controllers\Api\ProductPackController;
use App\Http\Controllers\Api\PrescriptionOfferController;
use App\Http\Controllers\Api\CashClosureController;
use App\Http\Controllers\Api\FinancialStatementController;
use App\Http\Controllers\Api\GeneralSettingController;
use App\Http\Controllers\Api\EmailSyncConfigController;
use App\Http\Controllers\Api\ProductFailureController;
use App\Http\Controllers\Api\SpecialtyController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Public\SupplierPublicUploadController;
use App\Http\Controllers\Public\SupplierOrderResponseController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\FiscalPrinterController;
use App\Http\Controllers\Api\FactoryFiscalController;
use App\Http\Controllers\Api\IaAssistantActionController;
use App\Http\Controllers\Api\DishController;
use App\Http\Controllers\Api\ModifierGroupController;
use App\Http\Controllers\Api\EcommerceController;

// a2 Softway Python Bridge (PUBLIC/TOKEN-FREE JUST LIKE FISCAL PRINTER BRIDGE)
Route::prefix('configuration/data-import/a2')->group(function () {
    Route::get('/poll-tasks', [\App\Http\Controllers\Api\A2DataImportController::class, 'pollPendingTask']);
    Route::post('/submit-task/{task}', [\App\Http\Controllers\Api\A2DataImportController::class, 'submitTaskResult']);
    Route::post('/stream-sync', [\App\Http\Controllers\Api\A2DataImportController::class, 'streamSync']);
});

// Fiscal Printer Bridge (OUTSIDE AUTH TO AVOID LOGIN ISSUES IN PYTHON / LOCAL APPS)
Route::prefix('fiscal')->group(function () {
    Route::get('/pending', [FiscalPrinterController::class, 'getPending']);
    Route::patch('/confirm/{id}', [FiscalPrinterController::class, 'confirm']);
    
    // Rutas para comandos generales (Python Bridge)
    Route::get('/commands/status', [FiscalPrinterController::class, 'checkStatus']);
    Route::get('/commands/history', [FiscalPrinterController::class, 'history']);
    Route::get('/commands/pending', [FiscalPrinterController::class, 'getPendingCommand']);
    Route::patch('/commands/{id}/confirm', [FiscalPrinterController::class, 'confirmCommand']);
    
    // Nueva ruta de réplica
    Route::patch('/confirm-replica/{id}', [FiscalPrinterController::class, 'confirmReplica']);

    // Rutas dedicadas para The Factory HKA (TCP / Directo)
    Route::prefix('factory')->group(function () {
        Route::post('/test-connection', [FactoryFiscalController::class, 'testConnection']);
        Route::post('/print-invoice/{id}', [FactoryFiscalController::class, 'printInvoice']);
        Route::post('/credit-note', [FactoryFiscalController::class, 'printCreditNote']);
        Route::post('/report-x', [FactoryFiscalController::class, 'printReportX']);
        Route::post('/report-z', [FactoryFiscalController::class, 'printReportZ']);
        Route::get('/status-s1', [FactoryFiscalController::class, 'getStatusS1']);
    });
});

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Rutas de autenticación
Route::post("/login", [LoginController::class, "login"])->middleware('throttle:login')->name('login');
Route::post("/two-factor-challenge", [LoginController::class, "verify2FA"])->middleware('throttle:login');

// Rutas públicas (no requieren autenticación ni middleware de estado)
Route::get("/public/bootstrap-config", [\App\Http\Controllers\Api\BootstrapConfigController::class, "index"]);
Route::get("/public/exchange-rates", [ResourceController::class, "getExchangeRates"]);
Route::get("/public/suppliers/upload/{token}", [SupplierPublicUploadController::class, "show"]);
Route::post("/public/suppliers/upload/{token}", [SupplierPublicUploadController::class, "upload"]);
Route::get("/public/orders/{hash}", [SupplierOrderResponseController::class, "show"]);

// Master Catalog API (Lecturas M2M para instancias esclavas; escrituras restringidas a contexto Maestro)
Route::prefix('v1/master-catalog')->middleware('master_catalog')->group(function () {
    Route::get('/lookup', [\App\Http\Controllers\Api\MasterCatalogController::class, 'lookup']);
    Route::post('/lookup-bulk', [\App\Http\Controllers\Api\MasterCatalogController::class, 'lookupBulk']);
    Route::get('/bulk-export', [\App\Http\Controllers\Api\MasterCatalogController::class, 'bulkExport']);

    Route::middleware('master_context')->group(function () {
        Route::post('/products', [\App\Http\Controllers\Api\MasterCatalogController::class, 'store']);
        Route::post('/laboratories', [\App\Http\Controllers\Api\MasterCatalogController::class, 'storeLaboratory']);
        Route::post('/groups', [\App\Http\Controllers\Api\MasterCatalogController::class, 'storeGroup']);
        Route::post('/suppliers', [\App\Http\Controllers\Api\MasterCatalogController::class, 'storeSupplier']);
        Route::post('/origins', [\App\Http\Controllers\Api\MasterCatalogController::class, 'storeOrigin']);
        Route::post('/categories', [\App\Http\Controllers\Api\MasterCatalogController::class, 'storeCategory']);
    });
});
Route::post("/public/orders/{hash}/respond", [SupplierOrderResponseController::class, "respond"]);

Route::post("/public/reservations/webhook", [\App\Http\Controllers\Api\ReservationController::class, "webhook"]);
Route::post("/public/mafarta/receive-token", [\App\Http\Controllers\Api\SupplierScraperController::class, "receivePublicMafartaToken"]);
Route::get("/public/reservations/confirm-direct/{id}", [\App\Http\Controllers\Api\ReservationController::class, "confirmDirect"]);
Route::get("/public/reservations", [\App\Http\Controllers\Api\ReservationController::class, "index"]);
Route::post("/public/reservations", [\App\Http\Controllers\Api\ReservationController::class, "store"]);
Route::get("/public/reservations/search-to-cancel", [\App\Http\Controllers\Api\ReservationController::class, "searchToCancel"]);
Route::post("/public/reservations/{id}/request-cancellation", [\App\Http\Controllers\Api\ReservationController::class, "requestCancellation"]);
Route::get("/public/reservations/{id}/confirm-cancellation", [\App\Http\Controllers\Api\ReservationController::class, "confirmCancellationByAdmin"]);
Route::patch("/public/reservations/{id}/confirm", [\App\Http\Controllers\Api\ReservationController::class, "publicConfirm"]);

Route::post("/public/telegram/webhook", [\App\Http\Controllers\Api\TelegramWebhookController::class, "handle"]);
Route::get("/public/clients/identification/{identification}", [\App\Http\Controllers\Api\ClientController::class, "consultByIdentification"]);
Route::post("/public/visits", [\App\Http\Controllers\Api\BookingVisitController::class, "store"]);

// Rutas de E-commerce TOVA
Route::get("/public/ecommerce/products", [EcommerceController::class, "getProducts"]);
Route::get("/public/ecommerce/categories", [EcommerceController::class, "getCategories"]);
Route::post("/public/ecommerce/checkout", [EcommerceController::class, "checkout"]);
// Consulta CNE pública para autocompletar datos del cliente en la tienda virtual
Route::post("/public/clients/cne-verify", [\App\Http\Controllers\Api\ClientController::class, "verifyCne"]);
Route::get("/public/general-settings", [GeneralSettingController::class, "index"]);
Route::get("/public/general-settings/presets", [GeneralSettingController::class, "presets"]);
Route::post("/public/licenses/verify", [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, "verifyLicense"]);
Route::get("/public/saas/plans", [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, "plans"]);
Route::get("/public/tenants/{id}/logo", [\App\Http\Controllers\Api\Central\TenantManagementController::class, "showLogo"]);
Route::get("/public/saas/tenants/{tenantId}/report-cash-payment", [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, "reportCashPayment"])->name("saas.report-cash-payment");

// Rutas de administración de órdenes de e-commerce (dentro del bloque auth:sanctum)
Route::middleware(["auth:sanctum", "block_seller_erp", "throttle:api"])->group(function () {
    Route::get("/ecommerce/admin/orders", [EcommerceController::class, "getAdminOrders"]);
    Route::post("/ecommerce/admin/orders/{id}/approve", [EcommerceController::class, "approveOrder"]);
    Route::post("/ecommerce/admin/orders/{id}/cancel", [EcommerceController::class, "cancelOrder"]);
    Route::post("/ecommerce/admin/orders/{id}/ship", [EcommerceController::class, "shipOrder"]);
    Route::post("/ecommerce/admin/orders/{id}/complete", [EcommerceController::class, "completeOrder"]);
});

// Rutas protegidas que requieren autenticación (Sanctum)
Route::middleware(["auth:sanctum", "block_seller_erp", "throttle:api"])->group(function () {
    Route::get('/reservations', [\App\Http\Controllers\Api\ReservationController::class, 'index']);
    Route::post('/reservations', [\App\Http\Controllers\Api\ReservationController::class, 'store']);
    Route::patch('/reservations/{id}/status', [\App\Http\Controllers\Api\ReservationController::class, 'updateStatus']);
    Route::delete('/reservations/{id}', [\App\Http\Controllers\Api\ReservationController::class, 'destroy']);
    Route::post('/fixed-schedules', [\App\Http\Controllers\Api\FixedScheduleController::class, 'store']);
    Route::put('/fixed-schedules/{id}', [\App\Http\Controllers\Api\FixedScheduleController::class, 'update']);
    Route::delete('/fixed-schedules/{id}', [\App\Http\Controllers\Api\FixedScheduleController::class, 'destroy']);

    Route::prefix('telegram')->group(function () {
        Route::get('/config', [\App\Http\Controllers\Api\TelegramConfigController::class, 'getConfig']);
        Route::put('/config', [\App\Http\Controllers\Api\TelegramConfigController::class, 'updateConfig']);
        Route::post('/webhook/register', [\App\Http\Controllers\Api\TelegramConfigController::class, 'registerWebhook']);
        Route::get('/webhook/status', [\App\Http\Controllers\Api\TelegramConfigController::class, 'getWebhookStatus']);

        // Rutas de Múltiples Canales
        Route::get('/channels', [\App\Http\Controllers\Api\TelegramConfigController::class, 'getChannels']);
        Route::post('/channels', [\App\Http\Controllers\Api\TelegramConfigController::class, 'storeChannel']);
        Route::put('/channels/{id}', [\App\Http\Controllers\Api\TelegramConfigController::class, 'updateChannel']);
        Route::patch('/channels/{id}/toggle', [\App\Http\Controllers\Api\TelegramConfigController::class, 'toggleChannel']);
        Route::delete('/channels/{id}', [\App\Http\Controllers\Api\TelegramConfigController::class, 'deleteChannel']);
        Route::post('/channels/{id}/test', [\App\Http\Controllers\Api\TelegramConfigController::class, 'testChannelMessage']);

        // Rutas de Comandos por Módulo
        Route::get('/commands/{module}', [\App\Http\Controllers\Api\TelegramConfigController::class, 'getModuleCommands']);
        Route::patch('/commands/{id}/toggle', [\App\Http\Controllers\Api\TelegramConfigController::class, 'toggleCommand']);
        Route::put('/commands/{id}', [\App\Http\Controllers\Api\TelegramConfigController::class, 'updateCommand']);
        Route::post('/commands/{id}/test', [\App\Http\Controllers\Api\TelegramConfigController::class, 'testCommandMessage']);
    });

    Route::get('/general-settings', [GeneralSettingController::class, 'index']);

    // Chat de ayuda contextual con IA (solo documentación Markdown estática)
    Route::post('/help-chat/ask', [\App\Http\Controllers\Api\HelpChatController::class, 'ask'])
        ->middleware('throttle:20,1');
    Route::post('/import-csv', [\App\Http\Controllers\Api\DataImportController::class, 'importCsv']);
    Route::post('/import-external-catalog', [\App\Http\Controllers\Api\DataImportController::class, 'importExternalCatalog']);
    Route::post('/import-hybrid-onboarding', [\App\Http\Controllers\Api\DataImportController::class, 'importHybridOnboarding']);
    Route::post('/import-hybrid/analyze-payables', [\App\Http\Controllers\Api\DataImportController::class, 'analyzeSupplierPayables']);
    Route::post('/import-hybrid/process-payables', [\App\Http\Controllers\Api\DataImportController::class, 'processSupplierPayables']);
    Route::post('/import-hybrid/analyze-clients', [\App\Http\Controllers\Api\DataImportController::class, 'analyzeClients']);
    Route::post('/import-hybrid/process-clients', [\App\Http\Controllers\Api\DataImportController::class, 'processClients']);
    Route::post('/import-hybrid/analyze-sales', [\App\Http\Controllers\Api\DataImportController::class, 'analyzeSalesOrders']);
    Route::post('/import-hybrid/process-sales', [\App\Http\Controllers\Api\DataImportController::class, 'processSalesOrders']);

    // Rutas de Importación de Catálogo Master para Droguería
    Route::prefix('import/drogueria')->group(function () {
        Route::get('/master-suppliers', [\App\Http\Controllers\Api\Import\DrogueriaCatalogImportController::class, 'getMasterSuppliers']);
        Route::get('/master-suppliers/{supplierId}/preview', [\App\Http\Controllers\Api\Import\DrogueriaCatalogImportController::class, 'previewCatalog']);
        Route::post('/execute', [\App\Http\Controllers\Api\Import\DrogueriaCatalogImportController::class, 'executeImport']);
    });

    // Rutas de Integración a2 Softway Web (Protegidas)
    Route::prefix('configuration/data-import/a2')->group(function () {
        Route::post('/request-preview', [\App\Http\Controllers\Api\A2DataImportController::class, 'requestPreview']);
        Route::get('/task/{task}', [\App\Http\Controllers\Api\A2DataImportController::class, 'checkTaskStatus']);
        Route::post('/execute-import', [\App\Http\Controllers\Api\A2DataImportController::class, 'executeImport']);
    });

    // Rutas de Importación PSKloud (paquete optimizado .zip)
    Route::prefix('configuration/data-import/pskloud')->group(function () {
        Route::post('/preview', [\App\Http\Controllers\Api\PskloudImportController::class, 'preview']);
        Route::post('/execute', [\App\Http\Controllers\Api\PskloudImportController::class, 'execute']);
    });

    // Rutas de Importación Ensalud (paquete optimizado .zip con lotes y normalización)
    Route::prefix('configuration/data-import/ensalud')->group(function () {
        Route::post('/preview', [\App\Http\Controllers\Api\PskloudImportController::class, 'preview']);
        Route::post('/execute', [\App\Http\Controllers\Api\PskloudImportController::class, 'execute']);

        // Importación dedicada de cierres de caja históricos desde JSON
        Route::prefix('cash-closings')->group(function () {
            Route::get('/sellers', [\App\Http\Controllers\Api\CashClosingsJsonImportController::class, 'sellers']);
            Route::post('/preview', [\App\Http\Controllers\Api\CashClosingsJsonImportController::class, 'preview']);
            Route::post('/execute', [\App\Http\Controllers\Api\CashClosingsJsonImportController::class, 'execute']);
        });

        // Importación interactiva de facturas de compra en Bs desde JSON
        Route::prefix('invoices')->group(function () {
            Route::get('/suppliers', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'suppliers']);
            Route::get('/search-products', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'searchProducts']);
            Route::get('/lookup-barcode', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'lookupBarcode']);
            Route::post('/preview', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'preview']);
            Route::post('/preview-document', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'previewDocument']);
            Route::get('/temp-document/{token}', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'tempDocument']);
            Route::post('/execute', [\App\Http\Controllers\Api\InvoicesJsonImportController::class, 'execute']);
        });

        // Importación de Reportes Z y Libros de Ventas históricos desde JSON
        Route::prefix('z-reports')->group(function () {
            Route::post('/preview', [\App\Http\Controllers\Api\ZReportsJsonImportController::class, 'preview']);
            Route::post('/execute', [\App\Http\Controllers\Api\ZReportsJsonImportController::class, 'execute']);
        });
    });


    // Rutas de Finanzas (Estado de Resultados) - Protegidas por autenticación
    Route::prefix("finances")->group(function () {
        Route::get("/income-statement", [FinancialStatementController::class, "index"]);
        Route::get("/income-statement/summary", [FinancialStatementController::class, "getSummary"]);
        Route::get("/income-statement/details", [FinancialStatementController::class, "getDetails"]);
        Route::post("/income-statement/reset", [FinancialStatementController::class, "reset"]);
    });

    Route::get("/my-assigned-labs", function (Request $request) {
        return response()->json(
            \App\Models\Laboratory::whereHas('employees', function($q) use ($request) {
                $q->where('user_id', $request->user()->id);
            })->select('id', 'name')->get()
        );
    });
    Route::get("/my-assigned-products", function (Request $request) {
        $userId = $request->user()->id;
        $employee = \App\Models\Employee::where('user_id', $userId)->first();
        if (!$employee) return response()->json([]);
        return response()->json($employee->products()->pluck('products.id'));
    });
    Route::get("/user", function (Request $request) {
        // Query fresca con eager loading garantizado
        $user = \App\Models\User::with(['employee.laboratories', 'role'])->find($request->user()->id);
        if ($user) {
            $user->setAttribute(
                'product_permissions',
                app(\App\Services\Products\ProductPermissionService::class)->getCapabilitiesForUser($user)
            );
        }
        return $user;
    });
    Route::get('/user/config', function (Request $request) {
        return $request->user()->load('config');
    });
    Route::post('/user/update-sort-config', [UserController::class, 'updateSortConfig']);
    Route::get('/user/ui-preferences', [UserPreferenceController::class, 'index']);
    Route::post('/user/ui-preferences', [UserPreferenceController::class, 'update']);
    Route::post("/logout", [LoginController::class, "logout"]);

    // Rutas de Productos (protegidas por ProductPolicy)
    Route::get('/products', [ProductController::class, 'index'])->middleware('can:viewAny,App\Models\Product');
    Route::get('/products/kpis', [ProductController::class, 'kpis'])->middleware('can:viewAny,App\Models\Product');
    Route::get('/products/incomplete', [ProductController::class, 'incomplete'])->middleware('can:viewAny,App\Models\Product');
    Route::get('/products/without-group', [ProductController::class, 'withoutGroup'])->middleware('can:viewAny,App\Models\Product');
    Route::post('/products/without-group/ai-propose', [ProductController::class, 'proposeGroupsAi'])->middleware('can:update,App\Models\Product');
    Route::post('/products/without-group/ai-approve', [ProductController::class, 'approveGroupsAi'])->middleware('can:update,App\Models\Product');
    Route::get('/productsAll', [ProductController::class, 'getProducts'])->middleware('can:viewAny,App\Models\Product');
    Route::get('/products/autocomplete', [ProductController::class, 'forAutocomplete'])->middleware('can:viewAny,App\Models\Product');
    Route::put('/products/{product}', [ProductController::class, 'updateProducts'])->middleware('can:updateOrEditPrice,product');
    Route::get('/products/{product}/stock', [ProductController::class, 'getStock'])->middleware('can:view,product');
    Route::patch('/products/incomplete/{product}', [ProductController::class, 'updateIncomplete'])->middleware('can:update,product');
    Route::patch('/products/without-group/{product}', [ProductController::class, 'updateProductGroup'])->middleware('can:update,product');
    Route::get('/products/{product}/stats', [ProductController::class, 'getStats'])->middleware('can:view,product');
    Route::get('/products/{product}/price-history', [ProductController::class, 'priceHistory'])->middleware('can:view,product');
    Route::get('/products/{product}/regulatory-summary', [ProductController::class, 'regulatorySummary'])->middleware('can:view,product');
    Route::get('/products/{product}/profitability', [ProductController::class, 'profitability'])->middleware(['can:view,product', 'can:viewCost,App\Models\Product']);
    Route::get('/products/{product}/next-lot-number', [ProductController::class, 'getNextLotNumber'])->middleware('can:view,product');
    Route::post('/products/bulk-actions', [ProductController::class, 'bulkActions']);
    Route::post('/products', [ProductController::class, 'store'])->middleware('can:create,App\Models\Product');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])->middleware('can:delete,product');
    Route::post('/products/{id}/restore', [ProductController::class, 'restore'])->middleware('can:restore,App\Models\Product');
    Route::get('/products/export', [ProductController::class, 'export'])->middleware('can:export,App\Models\Product');
    Route::post('/products/shelf-labels', [ProductController::class, 'shelfLabels'])->middleware('can:viewAny,App\Models\Product');
    Route::post('/products/{product}/toggle-scarce', [ProductController::class, 'toggleScarce'])->middleware('can:update,product');
    Route::post('/products/{product}/toggle-active', [ProductController::class, 'toggleActive'])->middleware('can:update,product');
    Route::post('/public/ecommerce/products/{id}/toggle-favorite', [EcommerceController::class, 'toggleFavorite'])->middleware('can:update,App\Models\Product');
    Route::delete('/products/{product}/unassign-group', [ProductController::class, 'unassignProductFromGroup'])->middleware('can:update,product');
    Route::get('/products/search-by-barcode', [ProductController::class, 'searchByBarcode'])->middleware('can:viewAny,App\Models\Product');
    Route::get('/catalog/master-lookup', [\App\Http\Controllers\Api\CatalogLookupController::class, 'lookup']);
    Route::get('/products/inventory/value', [ProductController::class, 'getInventoryValue'])->middleware('can:viewCost,App\Models\Product');
    Route::post('/products/merge', [ProductController::class, 'merge'])->middleware('can:merge,App\Models\Product');
    Route::post('/products/demo-sync-from-master', [\App\Http\Controllers\Api\DemoSyncController::class, 'syncProductsFromMaster'])->middleware('can:create,App\Models\Product');

    // Rutas de Grupos de Productos
    Route::get("/groups", [GroupController::class, "index"]);
    Route::post("/groups", [GroupController::class, "store"]);
    Route::get("/groups/search", [GroupController::class, "search"]);
    Route::put("/groups/{group}", [GroupController::class, "update"]);
    Route::delete("/groups/{group}", [GroupController::class, "destroy"]);
    Route::get("/groups/consult-all", [GroupController::class, "consultAll"]);
    Route::post("/groups/{group}/associate-products", [GroupController::class, "associateProducts"]);

    // Rutas de Recursos Básicos (Laboratorios, Orígenes, Categorías, Proveedores, Códigos de Barras)
    Route::get("/laboratories", [ResourceController::class, "getLaboratories"]);
    Route::get("/laboratory-groups", [ResourceController::class, "getLaboratoryGroups"]);
    Route::post("/laboratories", [ResourceController::class, "storeLaboratory"]);

    // Alias directo para Categorías de Gastos (/api/expenses/category)
    Route::prefix("expenses/category")->group(function () {
        Route::get("/", [ExpenseCategoryController::class, "getAll"]);
        Route::post("/", [ExpenseCategoryController::class, "store"]);
        Route::put("/{id}", [ExpenseCategoryController::class, "update"]);
        Route::delete("/{id}", [ExpenseCategoryController::class, "destroy"]);
    });

    // Gestión Administrativa de Laboratorios
    Route::prefix('inventory/laboratories-manage')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'index']);
        Route::get('/groups', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'groups']);
        Route::post('/sync-master', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'syncFromMaster']);
        Route::post('/merge', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'merge']);
        Route::post('/', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'store']);
        Route::post('/groups', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'storeGroup']);
        Route::delete('/groups/{group}', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'destroyGroup']);
        Route::delete('/{laboratory}', [\App\Http\Controllers\Api\Inventory\LaboratoryManagementController::class, 'destroy']);
    });

    // Gestión Administrativa de Categorías de Inventario
    Route::prefix('inventory/categories-manage')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Inventory\CategoryManagementController::class, 'index']);
        Route::post('/ai-categorize', [\App\Http\Controllers\Api\Inventory\CategoryManagementController::class, 'aiCategorize']);
        Route::post('/', [\App\Http\Controllers\Api\Inventory\CategoryManagementController::class, 'store']);
        Route::delete('/{category}', [\App\Http\Controllers\Api\Inventory\CategoryManagementController::class, 'destroy']);
    });
    Route::get("/origins", [ResourceController::class, "getOrigins"]);
    Route::post("/origins", [ResourceController::class, "storeOrigin"]);
    Route::get("/categories", [ResourceController::class, "getCategories"]);
    Route::apiResource("locations", LocationController::class);
    Route::post("dishes/remove-fixed-costs-recalculate", [DishController::class, "removeFixedCostsAndRecalculate"]);
    Route::apiResource("dishes", DishController::class);
    Route::apiResource("modifier-groups", ModifierGroupController::class);
    Route::apiResource("kitchen-stations", \App\Http\Controllers\Api\KitchenStationController::class);

    // Rutas KDS (Kitchen Display System)
    Route::prefix("kds")->group(function () {
        Route::get("tickets", [\App\Http\Controllers\Api\KdsController::class, "index"]);
        Route::get("metrics", [\App\Http\Controllers\Api\KdsController::class, "metrics"]);
        Route::post("orders/{order}/send", [\App\Http\Controllers\Api\KdsController::class, "sendToKitchen"]);
        Route::patch("items/{orderDetail}/status", [\App\Http\Controllers\Api\KdsController::class, "updateItemStatus"]);
        Route::post("orders/{order}/bump", [\App\Http\Controllers\Api\KdsController::class, "bumpTicket"]);
    });

    // Rutas de Salón, Mesas, Pre-cuenta y División de Cuentas (Fase 3)
    Route::prefix("dining-floor")->group(function () {
        Route::get("overview", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "overview"]);
        Route::post("zones", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "storeZone"]);
        Route::put("zones/{zone}", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "updateZone"]);
        Route::delete("zones/{zone}", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "destroyZone"]);

        Route::post("tables", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "storeTable"]);
        Route::put("tables/{table}", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "updateTable"]);
        Route::delete("tables/{table}", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "destroyTable"]);

        Route::post("layout", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "updateLayout"]);
        Route::post("tables/{table}/open-order", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "openOrder"]);
        Route::post("tables/{table}/transfer", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "transfer"]);
        Route::post("tables/{table}/release", [\App\Http\Controllers\Api\Restaurant\DiningFloorController::class, "release"]);
    });

    Route::prefix("orders/{order}")->group(function () {
        Route::post("pre-bill", [\App\Http\Controllers\Api\Restaurant\PreBillController::class, "generate"]);
        Route::delete("pre-bill", [\App\Http\Controllers\Api\Restaurant\PreBillController::class, "cancel"]);
        Route::post("split", [\App\Http\Controllers\Api\Restaurant\SplitCheckController::class, "split"]);
    });

    // Rutas de Producción en Lote (Sub-recetas) y Mermas de Cocina (Fase 4)
    Route::prefix("restaurant/production")->group(function () {
        Route::get("orders", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "listProduction"]);
        Route::post("orders", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "storeProduction"]);
        Route::post("sub-recipes", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "storeSubRecipe"]);
        Route::put("sub-recipes/{dish}", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "updateSubRecipe"]);
        Route::delete("orders/{productionOrder}", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "cancelProduction"]);
    });

    Route::prefix("restaurant/waste")->group(function () {
        Route::get("records", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "listWaste"]);
        Route::post("records", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "storeWaste"]);
        Route::post("records/{kitchenWaste}/approve", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "approveWaste"]);
        Route::post("records/{kitchenWaste}/reject", [\App\Http\Controllers\Api\Restaurant\ProductionAndWasteController::class, "rejectWaste"]);
    });

    // Rutas de Reservas Gastronómicas de Salón (Fase 5)
    Route::prefix("restaurant/reservations")->group(function () {
        Route::get("/", [\App\Http\Controllers\Api\Restaurant\DiningReservationController::class, "index"]);
        Route::post("/", [\App\Http\Controllers\Api\Restaurant\DiningReservationController::class, "store"]);
        Route::post("/{reservation}/check-in", [\App\Http\Controllers\Api\Restaurant\DiningReservationController::class, "checkIn"]);
        Route::delete("/{reservation}", [\App\Http\Controllers\Api\Restaurant\DiningReservationController::class, "cancel"]);
    });

    // Rutas de Simulación de Tráfico en Vivo (Live Simulator Suite)
    Route::prefix("restaurant/simulator")->group(function () {
        Route::get("status", [\App\Http\Controllers\Api\Restaurant\RestaurantSimulatorController::class, "status"]);
        Route::post("trigger-order", [\App\Http\Controllers\Api\Restaurant\RestaurantSimulatorController::class, "triggerOrder"]);
        Route::post("advance-kitchen", [\App\Http\Controllers\Api\Restaurant\RestaurantSimulatorController::class, "advanceKitchen"]);
        Route::post("trigger-guest", [\App\Http\Controllers\Api\Restaurant\RestaurantSimulatorController::class, "triggerGuestAction"]);
        Route::post("trigger-cycle", [\App\Http\Controllers\Api\Restaurant\RestaurantSimulatorController::class, "triggerCycle"]);
        Route::post("reset", [\App\Http\Controllers\Api\Restaurant\RestaurantSimulatorController::class, "reset"]);
    });
    Route::get("/suppliers", [ResourceController::class, "getSuppliers"]);
    Route::get("/products/all", [ResourceController::class, "getAllProducts"]);
    Route::get("/barcode/{barcode}", [ResourceController::class, "findProductByBarcode"]);
    Route::get("/product/{product}", [ResourceController::class, "findProductById"]);

    // Rutas de Expiraciones
    Route::get("/products/expirations", [ExpirationController::class, "index"]);
    Route::get("/products/expirations-all", [ExpirationController::class, "getExpiringAll"]);
    Route::get("/products/expirations/export", [ExpirationController::class, "export"]);
    Route::put("/lots/{lot}/expire", [ExpirationController::class, "expire"]);
    Route::post("/lots/expire-multiple", [ExpirationController::class, "expireMultiple"]);
    Route::get("/expired-logs/summary", [ExpirationController::class, "getSummary"]);
    Route::get("/expired-logs", [ExpirationController::class, "getLotExpired"]);
    Route::post("/expirations/adjust-prices/preview", [App\Http\Controllers\Api\ExpirationController::class, "previewPriceAdjustment"]);
    Route::post("/expirations/adjust-expired-prices", [ExpirationController::class, "adjustExpiredProductsPrices"]);
    Route::get("/expirations/month/{month}/adjustment-status", [ExpirationController::class, "checkMonthAdjustmentStatus"]);
    Route::get("/price-adjustments", [ExpirationController::class, "getPriceAdjustmentHistory"]);
    Route::get("/price-adjustments/month/{month}", [ExpirationController::class, "getMonthPriceAdjustments"]);
    Route::get("/products/expirations/month/{month}/report", [ExpirationController::class, "downloadMonthlyReport"]);

    // Rutas de Donaciones
    Route::post("/donations", [DonationController::class, "create"]);
    Route::get("/donations/month/{month}/data", [DonationController::class, "getMonthlyDonationData"]);

    // Rutas de Lotes de Productos
    // Rutas específicas deben ir ANTES del resource para evitar conflictos
    Route::delete('/product-lots/clean-zero-quantity', [LotController::class, 'deleteLotsWithZeroQuantity'])->middleware('can:delete,App\Models\ProductLot');
    Route::post('/product-lots/batch-update', [LotController::class, 'batchUpdate'])->middleware('can:update,App\Models\ProductLot');
    Route::get('/product-lots/without-location', [LotController::class, 'lotsWithoutLocation'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::get('/inventory/products-pending-lotification', [LotController::class, 'getProductsPendingLotification'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::get('/product-lots/available-suppliers', [LotController::class, 'availableSuppliers'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::get('/product-lots/export', [LotController::class, 'export'])->middleware('can:export,App\Models\ProductLot');
    Route::get('/product-lots/kpis', [LotController::class, 'kpis'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::get('/product-lots', [LotController::class, 'index'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::post('/product-lots', [LotController::class, 'store'])->middleware('can:create,App\Models\ProductLot');
    Route::get('/product-lots/{product_lot}/status-logs', [LotController::class, 'statusLogs'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::put('/product-lots/{product_lot}', [LotController::class, 'update'])->middleware('can:update,product_lot');
    Route::patch('/product-lots/{product_lot}', [LotController::class, 'update'])->middleware('can:update,product_lot');
    Route::delete('/product-lots/{product_lot}', [LotController::class, 'destroy'])->middleware('can:delete,product_lot');
    Route::get('lots/available-stock/{productId}', [LotController::class, 'getAvailableStock'])->middleware('can:viewAny,App\Models\ProductLot');
    Route::get('lots/product/{productId}', [LotController::class, 'getProductLots'])->middleware('can:viewAny,App\Models\ProductLot');

    // Rutas de Inventario
    // Ejemplo: GET /api/inventory/cycle/1
    Route::get("/products/count", [InventoryCycleController::class, "getProductCount"]);
    Route::post("/products/count/{countId}/process", [InventoryCycleController::class, "processCountAction"]);
    Route::prefix("inventory")->group(function () {
        Route::get("cycle/active", [InventoryCycleController::class, "getActiveCycleStatus"])->name("inventory.cycle.active");
        Route::get("cycle/users-with-counts", [InventoryCycleController::class, "getUsersWithCounts"]);
        Route::get("products", [InventoryCycleController::class, "getProductsForInventory"])->name("inventory.products.index");
        Route::get("user-quota-status", [InventoryCycleController::class, "getUserQuotaStatus"]);
        Route::post("request-more-quota", [InventoryCycleController::class, "requestMoreQuotaProducts"]);
        Route::get("daily-quotas-matrix", [InventoryCycleController::class, "getDailyQuotasMatrix"]);
        Route::get("/cash-close-items", [InventoryCycleController::class, "getCashCloseItems"]);
        Route::post("/cycle/close", [InventoryCycleController::class, "closeActiveCycle"]);
        Route::post("/cycle/create", [InventoryCycleController::class, "createCycle"]);
        Route::get('/cycle/summary', [InventoryCycleController::class, 'getCycleSummary']);
        Route::get('/cycle/{cycleId}', [InventoryCycleController::class, 'getCycleInfo']);
        Route::prefix('count')->group(function () {
            Route::get('/invoices/count', [InventoryCycleController::class, 'getInvoiceCount']);
            Route::get('/sale/count', [InventoryCycleController::class, 'getSaleCount']);
            Route::post('/invoices/{countId}/process', [InventoryCycleController::class, 'processInvoiceCountAction']);
            Route::post('/sale/{countId}/process', [InventoryCycleController::class, 'processSaleCountAction']);
            Route::post('/invoice-count/{productId}', [InventoryCycleController::class, 'storeInvoiceCount']);
            Route::post('/sales-count/{productId}', [InventoryCycleController::class, 'storeSaleCount']);
            Route::get('/invoice-details-to-count', [InventoryCycleController::class, 'getInvoiceDetailsToCount']);
            Route::get('/sales-details-to-count', [InventoryCycleController::class, 'getSaleDetailsToCount']);
            Route::get('/', [InventoryCycleController::class, 'getProductCount']);
            Route::post('{product}', [InventoryCycleController::class, 'storeProductCount']);
            Route::post('{countId}/process', [InventoryCycleController::class, 'processCountAction']);
            Route::post('{count}/action', [InventoryCycleController::class, 'processCountAction']);
            Route::delete('{sourceType}/{id}', [InventoryCycleController::class, 'deleteCount']);
            Route::patch('{sourceType}/{id}/discrepancy', [InventoryCycleController::class, 'updateDiscrepancy']);
            Route::patch('{sourceType}/{id}/exemption', [InventoryCycleController::class, 'updateExemption']);
        });
        Route::prefix("statistics")->group(function () {
            Route::get("/", [InventoryCycleController::class, "getCountStatistics"])->name("inventory.statistics");
        });
        Route::prefix("stock")->group(function () {
            Route::post("/filter", [InventoryStockController::class, "filter"]);
            Route::post("/filter-without-paginate", [InventoryStockController::class, "filterWithoutPaginate"]);
            Route::get("/exportar/excel", [InventoryStockController::class, "exportarExcel"]);
            Route::post("/exportar/excel", [InventoryStockController::class, "exportarExcel"]);
        });
    });

    // Rutas de Ajustes de Inventario
    Route::post("/adjustments/{product}/validate-barcode", [InventoryAdjustmentController::class, "validateBarcode"]);
    Route::post("/adjustments/process-count", [InventoryAdjustmentController::class, "processCount"]);

    // Rutas de TPV
    Route::prefix("tpv")->group(function () {
        Route::get("/courts/all", function () {
            return response()->json(\App\Models\Court::all());
        });
        Route::get("/quotation", [QuotationController::class, "index"]);
        Route::get("/quotation/{product}", [QuotationController::class, "show"]);
        Route::get("/quotations/list", [QuotationController::class, "list"]);
        Route::get("/quotations/today", [QuotationController::class, "today"]);
        Route::post("/quotations", [QuotationController::class, "store"]);
        Route::put("/quotations/{quotationId}", [QuotationController::class, "update"]);
        Route::post("/quotations/{quotationId}/checkout", [QuotationController::class, "checkout"]);
        Route::post("/quotations/{quotationId}/reopen", [QuotationController::class, "reopen"]);
        Route::post("/quotations/{quotationId}/cancel", [QuotationController::class, "cancel"]);
        Route::get("/quotations/{quotationId}/products", [QuotationController::class, "showProducts"]);
        Route::get("/quotations/last-number", [QuotationController::class, "getLastNumber"]);
        Route::get("/order", [OrderController::class, "index"]);
        Route::get("/order/client/{Identification}", [OrderController::class, "consultByIdentification"]);
        Route::post('/orders', [OrderController::class, 'store']);
        Route::post('/orders/sync-contingency', [OrderController::class, 'syncContingencyOrder']);
        Route::get('/order/seller/my-open-order', [OrderController::class, 'getMyOpenOrder']);
        Route::get('/orders/reserved-list', [OrderController::class, 'getReservedOrders']);
        Route::post('/orders/{order}/activate', [OrderController::class, 'activateOrder']);
        Route::post('/orders/{order}/items', [OrderController::class, 'storeOrderItem']);
        Route::get('/zoom/product', [\App\Http\Controllers\Api\TpvZoomController::class, 'getProduct']);
        Route::post('/zoom/add-to-order', [\App\Http\Controllers\Api\TpvZoomController::class, 'addItem']);
        Route::patch('/orders/{order}', [OrderController::class, 'updateOrderTotals']);
        Route::patch('/orders/{order}/client', [OrderController::class, 'assignClient']);
        Route::delete('/orders/{order}/items/{item}', [OrderController::class, 'deleteOrderDetail']);
        Route::patch('/orders/{order}/abandon', [OrderController::class, 'abandonOrder']);
        Route::post('/orders/{orderId}/complete', [OrderController::class, 'completeOrder']);
        Route::post('/orders/{orderId}/fiscal-invoice', [OrderController::class, 'createAndPrintFiscalInvoice']);
        Route::get('/orders/{orderId}/fiscal-preview', [OrderController::class, 'previewFiscalInvoice']);
        Route::patch('/order/{order}/reserve', [OrderController::class, 'reserveOrder']);
        Route::patch('/order/{order}/reserveAdd', [OrderController::class, 'reserveAddOrder']);
        Route::get("/order/searchReserved", [OrderController::class, "getSearchReserved"]);
        Route::get('/orders', [OrderController::class, 'getOrders']);
        Route::get('/orders/summary', [OrderController::class, 'getSummary']);
        Route::get('/orders/cancelled', [OrderController::class, 'getCancelledOrder']);
        Route::get('/orders/completed', [OrderController::class, 'getcompletedOrder']);
        Route::get('/orders/all', [OrderController::class, 'getAllOrder']);
        Route::get('/orders/abandoned', [OrderController::class, 'getAbandonedOrder']);
        Route::get('/orders/{orderId}/print', [OrderController::class, 'getCPrintOrder']);
        Route::patch('/orders/{order}/cancelled', [OrderController::class, 'cancelledOrder']);
        Route::get('/credits', [CreditsController::class, 'index']);
        Route::delete('/credits', [CreditsController::class, 'destroy']);
        Route::put('/credits/status', [CreditsController::class, 'updateCreditStatus']);
        Route::post('/credits/complete', [CreditsController::class, 'completeCredits']);
        Route::post('/credits/details', [CreditsController::class, 'showDetails']);
        Route::get('/credits/payments', [CreditsController::class, 'payments']);
        Route::post('/credits/payments', [CreditsController::class, 'getPaymentHistory']);
        Route::delete('/credits/payments/{payment}', [CreditsController::class, 'destroyPayment']);
        Route::get('/credits/cashea', [CasheaCreditController::class, 'index']);
        Route::get('/credits/cashea/kpis', [CasheaCreditController::class, 'kpis']);
        Route::get('/credits/cashea/schedule', [CasheaCreditController::class, 'schedule']);
        Route::post('/credits/cashea/installments/{installment}/pay', [CasheaCreditController::class, 'payInstallment']);
        Route::get('/returns', [ReturnsController::class, 'index']);
        Route::post('/returns/search-orders', [ReturnsController::class, 'searchOrders']);
        Route::get('/returns/product/{productId}/lots', [ReturnsController::class, 'getProductLots']);
        Route::post('/returns/product', [ReturnsController::class, 'returnsProduct']);
        Route::patch('/returns/{returnEntryId}/{status}', [ReturnsController::class, 'updateReturnStatus']);
        Route::post('/returns/{returnEntryId}/approve', [ReturnsController::class, 'approve']);
        Route::post('/returns/{returnEntryId}/distribute-lots', [ReturnsController::class, 'distributeLots']);
        Route::post('/returns/{returnEntryId}/approve-with-distribution', [ReturnsController::class, 'approveWithDistribution']);
        Route::post('/returns/{returnEntryId}/retry-credit-note', [ReturnsController::class, 'retryCreditNote']);
        // Rutas de Promociones
        Route::prefix("promotions")->group(function () {
            Route::prefix("individual")->group(function () {
                Route::get('/', [IndividualOfferController::class, "index"]);
                Route::post('/', [IndividualOfferController::class, "store"]);
                Route::get('/{individual}/analytics', [IndividualOfferController::class, "analytics"]);
                Route::put('/{individual}', [IndividualOfferController::class, "update"]);
                Route::delete('/{individual}', [IndividualOfferController::class, 'destroy']);
            });
            Route::prefix("category")->group(function () {
                Route::get('/', [CategoryOfferController::class, "index"]);
                Route::post('/', [CategoryOfferController::class, "store"]);
                Route::put('/{category}', [CategoryOfferController::class, "update"]);
                Route::delete('/{category}', [CategoryOfferController::class, 'destroy']);
            });
            Route::prefix("company-offer")->group(function () {
                Route::get('/', [CompanyOfferController::class, "index"]);
                Route::post('/', [CompanyOfferController::class, "store"]);
                Route::put('/{companyOffer}', [CompanyOfferController::class, "update"]);
                Route::delete('/{companyOffer}', [CompanyOfferController::class, 'destroy']);
                Route::post('/{companyOffer}/recalculate', [CompanyOfferController::class, "recalculate"]);
            });
            Route::prefix("doctor-offer")->group(function () {
                Route::get('/', [DoctorOfferController::class, "index"]);
                Route::post('/', [DoctorOfferController::class, "store"]);
                Route::put('/{doctorOffer}', [DoctorOfferController::class, "update"]);
                Route::delete('/{doctorOffer}', [DoctorOfferController::class, 'destroy']);
            });
            Route::prefix("expiration-offer")->group(function () {
                Route::get('/', [ExpirationOfferController::class, "index"]);
                Route::post('/', [ExpirationOfferController::class, "store"]);
                Route::get('/{expirationOffer}/products', [ExpirationOfferController::class, "getProducts"]);
                Route::post('/{expirationOffer}/toggle-exclusion', [ExpirationOfferController::class, "toggleExclusion"]);
                Route::put('/{expirationOffer}', [ExpirationOfferController::class, "update"]);
                Route::delete('/{expirationOffer}', [ExpirationOfferController::class, 'destroy']);
                Route::get('/available-product-lots', [ExpirationOfferController::class, 'getAvailableProductLots']);
            });
            Route::prefix("product-packs")->group(function () {
                Route::get('/', [ProductPackController::class, "index"]);
                Route::post('/', [ProductPackController::class, "store"]);
                Route::get('/{productPack}', [ProductPackController::class, "show"]);
                Route::put('/{productPack}', [ProductPackController::class, "update"]);
                Route::delete('/{productPack}', [ProductPackController::class, 'destroy']);
            });
            Route::prefix("prescription-offer")->group(function () {
                Route::get('/', [PrescriptionOfferController::class, "index"]);
                Route::post('/', [PrescriptionOfferController::class, "store"]);
                Route::get('/{prescriptionOffer}', [PrescriptionOfferController::class, "show"]);
                Route::put('/{prescriptionOffer}', [PrescriptionOfferController::class, "update"]);
                Route::delete('/{prescriptionOffer}', [PrescriptionOfferController::class, 'destroy']);
            });
            Route::get('metrics', [\App\Http\Controllers\Api\GeneralPromotionController::class, 'metrics']);
            Route::post('orders/{order}/apply-coupon', [\App\Http\Controllers\Api\GeneralPromotionController::class, 'applyCoupon']);
            Route::apiResource("general-promotions", \App\Http\Controllers\Api\GeneralPromotionController::class);
        });
        //ruta para productos con fallas
        Route::post('/product-failure', [ProductFailureController::class, 'store'])->name('product-failure.store');
        Route::get('/heartbeat', function () {
            return response()->json(['status' => 'alive']);
        });//
    });
    Route::get('debito-fiscal', [OrderController::class, 'getDebitoFiscal']);
    Route::get('fiscal-history', [OrderController::class, 'getFiscalHistoryData']);


    //ruta de configuracion
    Route::post('/general-settings', [GeneralSettingController::class, 'store']);
    Route::get('/general-settings/presets', [GeneralSettingController::class, 'presets']);
    Route::post('/general-settings/apply-preset', [GeneralSettingController::class, 'applyPreset']);
    Route::post('/general-settings/custom-vertical', [GeneralSettingController::class, 'storeCustomPreset']);

    // Rutas de Configuración de Sincronización Gmail
    Route::prefix('configuration/email-sync')->group(function () {
        Route::get('/', [EmailSyncConfigController::class, 'show']);
        Route::post('/', [EmailSyncConfigController::class, 'update']);
        Route::post('/test', [EmailSyncConfigController::class, 'test']);
        Route::post('/run', [EmailSyncConfigController::class, 'runSync']);
    });

    // Rutas de Configuración de Correos Salientes y Plantillas de E-commerce
    Route::prefix('configuration/emails')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Configuration\EmailConfigurationController::class, 'getConfiguration']);
        Route::post('/', [\App\Http\Controllers\Api\Configuration\EmailConfigurationController::class, 'updateConfiguration']);
        Route::post('/test', [\App\Http\Controllers\Api\Configuration\EmailConfigurationController::class, 'testConnection']);
    });

    // Rutas de Configuración de Inteligencia Artificial (Gemini por BD con rotación automática de modelos)
    Route::prefix('configuration/ai')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\Configuration\AiConfigurationController::class, 'show']);
        Route::post('/', [\App\Http\Controllers\Api\Configuration\AiConfigurationController::class, 'update']);
        Route::post('/sync-models', [\App\Http\Controllers\Api\Configuration\AiConfigurationController::class, 'syncModels']);
        Route::post('/test', [\App\Http\Controllers\Api\Configuration\AiConfigurationController::class, 'test']);
        Route::post('/clear-cooldowns', [\App\Http\Controllers\Api\Configuration\AiConfigurationController::class, 'clearCooldowns']);
    });

    // Rutas del Dashboard
    Route::prefix('dashboard')->group(function () {
        Route::get('/total-income', [DashboardController::class, 'getTotalIncome']);
        Route::get('/deductible-expenses', [DashboardController::class, 'getDeductibleExpenses']);
        Route::get('/non-deductible-expenses', [DashboardController::class, 'getNonDeductibleExpenses']);
        Route::get('/revenue-report', [DashboardController::class, 'getRevenueReport']);
        Route::get('/fiscal-retentions', [DashboardController::class, 'getFiscalRetentions']);
        Route::get('/stats', [DashboardController::class, 'getStats']);
        Route::get('/units-sold', [DashboardController::class, 'getUnitsSold']);
        Route::get('/profit', [DashboardController::class, 'getProfit']);
        Route::get('/client-stats', [DashboardController::class, 'getClientStats']);
        Route::get('/popular-products', [DashboardController::class, 'getPopularProducts']);
        Route::get('/analytics-data', [DashboardController::class, 'getAnalyticsData']);
        Route::get('/employee-sales-amount', [DashboardController::class, 'getEmployeeSalesByAmount']);
        Route::get('/employee-sales-units', [DashboardController::class, 'getEmployeeSalesByUnits']);
        Route::get('/expiring-sold-products', [DashboardController::class, 'getSoldExpiringProducts']);
        Route::get('/minimarket-stats', [DashboardController::class, 'getMinimarketStats']);
    });

    // Rutas de Trazabilidad
    Route::prefix("sales/report")->controller(TraceabilityController::class)->group(function () {
        Route::get("/", "index")->name("api.sales.report.index");
        Route::get("/filterByPsychotropics", "filterByPsychotropics");
        Route::get("/export", "export")->name("api.sales.report.export");
        Route::get("/movement/{movement}", "getMovementDetails")->name("api.sales.report.movement.details");
        Route::post("/register-baseline-adjustments", "registerBaselineAdjustments");
    });

    // Rutas de CRM
    Route::prefix("crm")->group(function () {
            Route::prefix("doctors")->group(function () {
                Route::post("/", [DoctorController::class, "create"]);
                Route::post("/edit/{id}", [DoctorController::class, "edit"]);
                Route::get("/", [DoctorController::class, "consultAll"]);
                Route::get("/{id}", [DoctorController::class, "consultById"]);
                Route::delete("/{id}", [DoctorController::class, "deleteById"]);
                Route::post("/filtrar", [DoctorController::class, "filtrar"]);
                Route::post("/filtrar-sin-paginar", [DoctorController::class, "filtrarSinPaginar"]);
                Route::get("/exportar/excel", [DoctorController::class, "exportarExcel"]);
                Route::get("/help/check", [DoctorController::class, "helpCheck"]);
            });

            Route::prefix("specialties")->group(function () {
                Route::get("/", [SpecialtyController::class, "index"]);
            });

        Route::prefix("companies")->group(function () {
            Route::post("/", [CompanyController::class, "create"]);
            Route::get("/", [CompanyController::class, "consultAll"]);
            Route::get("/{id}", [CompanyController::class, "consultById"]);
            Route::delete("/{id}", [CompanyController::class, "deleteById"]);
            Route::post("/edit/{id}", [CompanyController::class, "edit"]);
            Route::post("/filtrar", [CompanyController::class, "filtrar"]);
            // Route::post("/filtrar-cliientes", [CompanyController::class, "filtrarClientes"]);
            Route::post("/filtrar-sin-paginar", [CompanyController::class, "filtrarSinPaginar"]);
            Route::get("/exportar/excel", [CompanyController::class, "exportarExcel"]);
        });

        Route::prefix("clients")->group(function () {
            Route::post("/", [ClientController::class, "create"]);
            Route::get("/", [ClientController::class, "consultAll"]);
            Route::get("/identification/{identification}", [ClientController::class, "consultByIdentification"]);
            Route::get("/{id}/stats", [ClientController::class, "stats"]);
            Route::get("/{id}", [ClientController::class, "consultById"]);
            Route::delete("/{id}", [ClientController::class, "deleteById"]);
            Route::post("/edit/{id}", [ClientController::class, "edit"]);
            Route::post("/{id}/update-company/{company_id}", [ClientController::class, "updateCompany"]);
            Route::post("/filtrar", [ClientController::class, "filtrar"]);
            Route::post("/filtrar-sin-paginar", [ClientController::class, "filtrarSinPaginar"]);
            Route::post("/count", [ClientController::class, "countByDateRange"]);
            Route::get("/exportar/excel", [ClientController::class, "exportarExcel"]);
            Route::post("/bulk-cleanup", [ClientController::class, "bulkCleanup"]);
            Route::post("/cne-verify", [ClientController::class, "verifyCne"]);
            Route::post("/bulk-cne-verify", [ClientController::class, "bulkVerifyCne"]);
        });

        Route::prefix("chronic-clients")->group(function () {
            Route::get("/", [ChronicClientController::class, "index"]);
            Route::get("/stats", [ChronicClientController::class, "stats"]);
            Route::get("/products-config", [ChronicClientController::class, "productsConfig"]);
            Route::put("/products-config/{id}", [ChronicClientController::class, "updateProductConfig"]);
            Route::post("/sync-ai", [ChronicClientController::class, "syncAi"]);
            Route::post("/mark-contacted", [ChronicClientController::class, "markContacted"]);
            Route::get("/check-availability/{clientId}", [ChronicClientController::class, "checkAvailability"]);
            Route::get("/daily-quotas-matrix", [ChronicClientController::class, "dailyQuotasMatrix"]);
            Route::delete("/remove-phone/{clientId}", [ChronicClientController::class, "removePhone"]);
        });

        Route::prefix("lottery")->group(function () {
            Route::post("/filtrar-ordenes-sin-paginar", [LotteryController::class, "filtrarOrdenesWithoutPaginate"]);
            Route::post("/filtrar-ordenes", [LotteryController::class, "filtrarOrdenesPaginate"]);
        });
    });

    Route::prefix('rrhh')->group(function () {
        Route::prefix('employee-performance')->group(function () {
            Route::get('/', [EmployeePerformanceController::class, 'index']);
            Route::post('/lock', [EmployeePerformanceController::class, 'lockMonth']);
        });
        Route::prefix('employees')->group(function () {
            Route::get('/', [EmployeeController::class, 'list']);
            Route::post('/', [EmployeeController::class, 'store']);
            Route::get('/{employee}', [EmployeeController::class, 'profile']);
            Route::get('/{employee}/vouchers', [EmployeeController::class, 'getVouchers']);
            Route::post('/{employee}/voucher', [EmployeeController::class, 'storeVoucher']);
            Route::delete('/{employee}', [EmployeeController::class, 'deleteEmployee']);
            Route::post('/{employee}/documents', [EmployeeController::class, 'storeDocuments']);
            Route::get('/{employee}/download/{file}', [EmployeeController::class, 'downloadDocument']);
            Route::delete('/vouchers/{voucher}', [EmployeeController::class, 'deleteVoucher']);
            Route::put('/{employee}', [EmployeeController::class, 'update']);
            Route::put('/{employee}/fire', [EmployeeController::class, 'fire']);
            Route::put('/{employee}/reset-2fa', [EmployeeController::class, 'reset2FA']);
            Route::get('/{employee}/performance', [EmployeePerformanceController::class, 'getPerformance']);
            Route::get('/{employee}/payments', [EmployeeController::class, 'getPayments']);
            Route::post('/{employee}/payments', [EmployeeController::class, 'storePaymentCalculation']);
            Route::put('/{employee}/payroll-settings', [EmployeeController::class, 'updatePayrollSettings']);
            Route::post('/{employee}/health-consumption', [EmployeeController::class, 'setHealthConsumption']);
        });

        Route::prefix('social-benefits')->group(function () {
            Route::get('/employees', [SocialBenefitController::class, 'index']);
            Route::post('/employees/{employee}/payment', [SocialBenefitController::class, 'payment']);
            Route::get('/employees/{employee}/settlement-data', [SocialBenefitController::class, 'getSettlementData']);
            Route::get('/employees/{employee}/download-settlement', [SocialBenefitController::class, 'downloadSettlement']);
            Route::post('/employees/{employee}/upload-signed-settlement', [SocialBenefitController::class, 'uploadSignedSettlement']);
            Route::get('/employees/{employee}/download-signed-settlement', [SocialBenefitController::class, 'downloadSignedSettlement']);
            Route::post('/employees/{employee}/fire', [SocialBenefitController::class, 'fire']);
        });

        Route::prefix('resignations')->group(function () {
            Route::post('/generate', [ResignationController::class, 'generateResignation']);
            Route::get('/', [ResignationController::class, 'listResignations']);
            Route::get('/stats', [ResignationController::class, 'getStats']);
            Route::put('/toggle-employee-status', [ResignationController::class, 'toggleEmployeeStatus']);
            Route::get('/{id}/download-pdf', [ResignationController::class, 'downloadResignationPdf']);
            Route::get('/{id}/edit', [ResignationController::class, 'getResignationForEdit']);
            Route::get('/employee/{employeeId}/edit', [ResignationController::class, 'getResignationForEditByEmployee']);
            Route::delete('/{id}', [ResignationController::class, 'deleteResignation']);
        });
    });

    // Gestión de Roles y Permisos de Menú
    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index']);
        Route::get('/list', [RoleController::class, 'list']);
        Route::post('/', [RoleController::class, 'store']);
        Route::get('/{id}', [RoleController::class, 'show']);
        Route::put('/{id}', [RoleController::class, 'update']);
        Route::put('/{id}/menu-permissions', [RoleController::class, 'updateMenuPermissions']);
        Route::delete('/{id}', [RoleController::class, 'destroy']);
    });

    Route::prefix("orders")->group(function () {
        Route::get("/psychotropics/pagination", [OrderController::class, "filtrarOrderPorpsychotropicsConPaginacion"]);
    });

    // Route::prefix("expenses")->group(function () {
//     Route::post("/", [ExpensesController::class, "filterWithoutPaginate"]);
//     Route::post("/create", [ExpensesController::class, "createExpense"]);
//     Route::post("/edit/{id}", [ExpensesController::class, "editExpense"]);
//     Route::post("/filter-paginate", [ExpensesController::class, "filterWithPaginate"]);
//     Route::post("/exportar/excel", [ExpensesController::class, "exportExcel"]);
//     Route::post("/change-status", [ExpensesController::class, "changeStatus"]);
//     Route::post("/upload-file-invoice", [ExpensesController::class, "uploadFileInvoice"]);
//     Route::prefix("category")->group(function () {
//         Route::get("/", [ExpenseCategoryController::class, "getAll"]);
//     });
// });

    // Ruta de fiscal
    Route::get("/history", [FiscalController::class, "index"]);
    Route::get("/history/export", [FiscalController::class, "export"]);
    Route::prefix("fiscal/z-reports")->group(function () {
        Route::get("/", [FiscalZReportController::class, "index"]);
        Route::get("/download-images", [FiscalZReportController::class, "downloadImages"]);
        Route::get("/{id}", [FiscalZReportController::class, "show"]);
        Route::put("/{id}/range", [FiscalZReportController::class, "updateRange"]);
        Route::post("/generate", [FiscalZReportController::class, "generate"]);
        Route::post("/{id}/verify", [FiscalZReportController::class, "verifyImage"]);
    });

    // Invoice
    Route::prefix('invoices')->name('invoices.')->controller(InvoiceController::class)->group(function () {
        Route::post('/demo-sync-pending', [\App\Http\Controllers\Api\DemoSyncController::class, 'syncPendingInvoices']);
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/match-barcode', 'matchBarcode')->name('match-barcode');
        Route::get('/{invoice}/details', 'getDetails')->name('details');
        Route::get('/{invoice}/suggested-details', 'getSuggestedDetails')->name('suggested-details');
        Route::put('/{invoice}/data', 'updateData')->name('updateData');
        Route::post('/{invoice}/approve', 'approve')->name('approve');
        Route::post('/{invoice}/reject', 'reject')->name('reject');
        Route::put('/{invoice}/return-pending', 'returnInvoiceToPendingStatus')->name('return.pending');
        Route::put('/{invoice}/locations', 'updateLocations')->name('locations.update');
        Route::get('/next-sequence', 'nextSequence')->name('next-sequence');
        Route::get('/{invoice}', 'show')->name('show');
        Route::put('/{invoice}/save-details', 'saveDetails')->name('details.save');
        Route::put('/{invoice}/finalize', 'finalize')->name('finalize');
        Route::post('/bulk-delete', 'bulkDelete')->name('bulk-delete');
        Route::post('/bulk-mark-as-ordered', 'bulkMarkAsOrdered')->name('bulk-mark-as-ordered');
        Route::post('/sync-all', 'syncAll')->name('sync-all');
        Route::post('/sync-dronena', 'syncDronena')->name('sync-dronena');
        Route::post('/sync-drocerca', 'syncDrocerca')->name('sync-drocerca');
        Route::post('/sync-mafarta', 'syncMafarta')->name('sync-mafarta');
        Route::post('/sync-cristmedicals', 'syncCristmedicals')->name('sync-cristmedicals');
        Route::post('/sync-dromega', 'syncDromega')->name('sync-dromega');
        Route::post('/sync-drosymca', 'syncDrosymca')->name('sync-drosymca');
        Route::delete('/{invoice}', 'destroy')->name('destroy');

        Route::put('/{invoice}', 'update')->name('update');
        Route::get('/supplier/debts', [InvoiceController::class, 'getSupplierDebts']);
        Route::post('/{invoice}/photo', 'uploadPhoto')->name('photo.upload');
    });

    // Alias directos para sincronización de bots
    Route::post('/sync-dronena', [InvoiceController::class, 'syncDronena']);
    Route::post('/sync-drocerca', [InvoiceController::class, 'syncDrocerca']);
    Route::post('/sync-mafarta', [InvoiceController::class, 'syncMafarta']);
    Route::post('/sync-cristmedicals', [InvoiceController::class, 'syncCristmedicals']);
    Route::post('/sync-dromega', [InvoiceController::class, 'syncDromega']);
    Route::post('/sync-drosymca', [InvoiceController::class, 'syncDrosymca']);

    // Infraestructura API REST oficial de Droguería Nena (paralela al flujo FTP/EDI)
    Route::prefix('dronena-api')->name('dronena-api.')->controller(\App\Http\Controllers\Api\Suppliers\DronenaApiController::class)->group(function () {
        Route::post('/test-connection', 'testConnection')->name('test-connection');
        Route::get('/client-info', 'clientInfo')->name('client-info');
        Route::get('/last-order', 'lastOrder')->name('last-order');
        Route::get('/branches', 'branches')->name('branches');
        Route::get('/catalog', 'catalog')->name('catalog');
        Route::get('/inventory', 'inventory')->name('inventory');
        Route::get('/stock', 'stock')->name('stock');
        Route::get('/recent-entries', 'recentEntries')->name('recent-entries');
        Route::get('/promotions', 'promotions')->name('promotions');
        Route::get('/orders/{orderCode}/status', 'orderStatus')->name('orders.status');
        Route::get('/orders/{orderCode}/shortages', 'orderShortages')->name('orders.shortages');
        Route::get('/orders/{orderCode}/invoices', 'orderInvoices')->name('orders.invoices');
        Route::get('/invoices/daily', 'dailyInvoices')->name('invoices.daily');
        Route::get('/invoices/{invoiceCode}', 'invoiceDetail')->name('invoices.detail');
        Route::get('/account-statement', 'accountStatement')->name('account-statement');
        Route::get('/documents/{documentCode}', 'documentDetail')->name('documents.detail');
    });

    // Devoluciones de Facturas
    Route::prefix('invoice-returns')->name('invoice-returns.')->controller(InvoiceReturnController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::patch('/{id}/status', 'updateStatus')->name('updateStatus');
        Route::patch('/invoice/{invoiceId}/status', 'updateInvoiceStatus')->name('updateInvoiceStatus');
    });

    // Catálogo Maestro de Proveedores (Directorio Master -> Tenant)
    Route::get('/suppliers-master-catalog', [\App\Http\Controllers\Api\SupplierMasterCatalogController::class, 'index']);
    Route::post('/suppliers-master-catalog/activate', [\App\Http\Controllers\Api\SupplierMasterCatalogController::class, 'activate']);
    Route::post('/master-suppliers/sync-from-all-tenants', [\App\Http\Controllers\Api\SupplierMasterCatalogController::class, 'syncFromAllTenants'])->middleware('master_context');
    Route::post('/master-catalog/sync-farmatodo-images', [\App\Http\Controllers\Api\MasterCatalogController::class, 'syncFarmatodoImages'])->middleware('master_context');
    Route::post('/master-catalog/consolidate-homologate', [\App\Http\Controllers\Api\MasterCatalogController::class, 'consolidateHomologate'])->middleware('master_context');
    Route::get('/master-catalog/consolidate-homologate/status', [\App\Http\Controllers\Api\MasterCatalogController::class, 'consolidateHomologateStatus'])->middleware('master_context');
    Route::prefix('master-catalog/normalization')->middleware('master_context')->group(function () {
        Route::get('/status', [\App\Http\Controllers\Api\MasterNormalizationController::class, 'status']);
        Route::post('/images/sync-batch', [\App\Http\Controllers\Api\MasterNormalizationController::class, 'runImageBatch']);
        Route::post('/images/reset-cycle', [\App\Http\Controllers\Api\MasterNormalizationController::class, 'resetImageCycle']);
        Route::post('/names/standardize-batch', [\App\Http\Controllers\Api\MasterNormalizationController::class, 'runNameBatch']);
        Route::post('/names/stop', [\App\Http\Controllers\Api\MasterNormalizationController::class, 'stopNameBatch']);
    });
    Route::prefix('master-catalog/laboratories')->middleware('master_context')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'index']);
        Route::get('/all', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'all']);
        Route::get('/groups', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'groups']);
        Route::post('/', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'store']);
        Route::post('/groups', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'storeGroup']);
        Route::delete('/groups/{id}', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'destroyGroup'])->whereNumber('id');
        Route::post('/duplicates/analyze', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'analyzeDuplicates']);
        Route::post('/duplicates/reject', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'rejectDuplicate']);
        Route::post('/long/analyze', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'analyzeLong']);
        Route::post('/bulk-delete', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'bulkDelete']);
        Route::post('/merge', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'merge']);
        Route::post('/purge-empty', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'purgeEmpty']);
        Route::get('/{id}', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'show'])->whereNumber('id');
        Route::delete('/{id}', [\App\Http\Controllers\Api\MasterLaboratoryController::class, 'destroy'])->whereNumber('id');
    });
    Route::prefix('master-catalog/change-requests')->middleware('master_context')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'index'])
            ->middleware('can:viewAny,App\Models\MasterProductChangeRequest');
        Route::get('/groups/all', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'groupsAll'])
            ->middleware('can:viewAny,App\Models\MasterProductChangeRequest');
        Route::get('/origins/all', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'originsAll'])
            ->middleware('can:viewAny,App\Models\MasterProductChangeRequest');
        Route::get('/tenants/all', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'tenantsAll'])
            ->middleware('can:viewAny,App\Models\MasterProductChangeRequest');
        Route::post('/bulk-approve', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'bulkApprove'])
            ->middleware('can:approve,App\Models\MasterProductChangeRequest');
        Route::post('/bulk-reject', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'bulkReject'])
            ->middleware('can:reject,App\Models\MasterProductChangeRequest');
        Route::post('/regenerate', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'regenerate'])
            ->middleware('can:approve,App\Models\MasterProductChangeRequest');
        Route::post('/{id}/approve', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'approve'])
            ->whereNumber('id')
            ->middleware('can:approve,App\Models\MasterProductChangeRequest');
        Route::post('/{id}/reject', [\App\Http\Controllers\Api\MasterProductChangeRequestController::class, 'reject'])
            ->whereNumber('id')
            ->middleware('can:reject,App\Models\MasterProductChangeRequest');
    });

    // Rutas de Proveedores
    Route::get('/suppliers/stats', [SupplierController::class, 'stats']);
    Route::resource("suppliers", SupplierController::class)->except(["create", "edit", "show"]);
    Route::get("/suppliers/lookup", [SupplierController::class, "lookup"]);
    Route::prefix("suppliers")->group(function () {
        Route::post('/bulk-delete', [SupplierController::class, 'bulkDestroy']);
        Route::get("/{supplier}/connection", [SupplierController::class, "connectionServiceSupplier"]);
        Route::post("/{supplier}/connection", [SupplierController::class, "saveConnectionConfig"]);
        Route::get("/supplier-connection-statuses", [SupplierController::class, "getConnectionStatus"]);
        Route::post("/{supplier}/payment-rules", [SupplierController::class, "storePaymentRules"]);
        Route::get("/{supplier}/payment-rules", [SupplierController::class, "getPaymentRules"]);
        Route::post("/{supplier}/laboratories", [SupplierController::class, "storeLaboratory"]);
        Route::get("/{supplier}/laboratories", [SupplierController::class, "getLaboratoryLinks"]);
        Route::get("/{supplier}/pending-invoices", [SupplierController::class, "getPendingInvoices"]);
        Route::post("/{supplier}/discounts", [SupplierController::class, "storeDiscounts"]);
        Route::get("/{supplier}/discounts", [SupplierController::class, "getDiscounts"]);
        Route::get("/{supplier}/products", [SupplierController::class, "getSupplierProducts"]);
        Route::get("/connections", [SupplierController::class, "getSupplierConnections"]);
        Route::get("available-products", [SupplierController::class, "getProducts"]);
        Route::get("available-laboratories", [SupplierController::class, "getLaboratories"]);
        Route::get("available-suppliers", [SupplierController::class, "getSuppliers"]);
        Route::get("compare-product", [SupplierController::class, "compareProduct"]);
        Route::post("bulk-quote", [SupplierController::class, "bulkQuote"]);
        Route::post("bulk-quote-text", [SupplierController::class, "bulkQuoteText"]);
        Route::get("market-history", [SupplierController::class, "marketHistory"]);
        Route::get("rnk1-deviations", [SupplierController::class, "rnk1Deviations"]);
        Route::get("rnk1-ranking", [SupplierController::class, "rnk1Ranking"]);
        Route::get("pending-orders-summary", [SupplierController::class, "pendingOrdersSummary"]);
        Route::get("generic-equivalents", [SupplierController::class, "genericEquivalents"]);
        Route::post("add-product-to-order", [SupplierController::class, "addProductToOrder"]);
        Route::post("/{supplier}/import", [SupplierController::class, "importData"]);
        Route::post("/{supplier}/save-structure", [SupplierController::class, "saveExcelStructure"]);
        Route::delete("/{supplier}/delete-products", [SupplierController::class, "deleteProducts"]);
        Route::get('/{supplier}/first-connection', [SupplierController::class, 'getSupplierFirstConnection']);
        Route::post('/{supplier}/apply-discount', [SupplierController::class, 'applyGlobalDiscount']);
        Route::post('/products/delete-old', [SupplierController::class, 'deleteOldProducts']);
        Route::post('/update-all-job', [SupplierController::class, 'dispatchUpdateAllJob']);
        Route::post('/demo-sync-from-tenants', [SupplierController::class, 'syncDemoFromTenants']);
        Route::post('/demo-sync-from-master', [\App\Http\Controllers\Api\DemoSyncController::class, 'syncSuppliersFromMaster']);
        Route::patch('/{id}/toggle-order', [SupplierController::class, 'toggleOrder']);
        Route::get('/disabled', [SupplierController::class, 'getDisabledSuppliers']);
        Route::patch('/{supplier}/toggle-status', [SupplierController::class, 'toggleSupplierStatus']);
        Route::patch('/product-suppliers/{productSupplier}/toggle-status', [SupplierController::class, 'toggleProductSupplierStatus']);
        Route::post("/{supplier}/generate-public-token", [SupplierController::class, "generatePublicToken"]);
        // Rutas de configuración e historial de conexión FTP/API autoadministrable
        Route::get('/{supplier}/connection-config', [SupplierController::class, 'getConnectionConfig']);
        Route::post('/{supplier}/connection-config', [SupplierController::class, 'saveConnectionConfig']);
        Route::post('/{supplier}/test-connection', [SupplierController::class, 'testConnection']);
        Route::delete('/{supplier}/connection-config/{type}', [SupplierController::class, 'deleteConnectionConfig']);
        Route::post('/{supplier}/mafarta-token', [\App\Http\Controllers\Api\SupplierScraperController::class, 'testMafartaToken']);
        Route::get('/{supplier}/connection-history', [SupplierController::class, 'getConnectionHistory']);
        Route::post('/merge', [SupplierController::class, 'merge']);
        Route::post('/propagate-merge', [SupplierController::class, 'propagateMergeToTenants']);
        Route::get('/structure-requests', [\App\Http\Controllers\Api\SupplierStructureRequestController::class, 'index']);
        Route::get('/structure-requests/pending-count', [\App\Http\Controllers\Api\SupplierStructureRequestController::class, 'pendingCount']);
        Route::post('/structure-requests/{id}/approve', [\App\Http\Controllers\Api\SupplierStructureRequestController::class, 'approve']);
        Route::post('/structure-requests/{id}/reject', [\App\Http\Controllers\Api\SupplierStructureRequestController::class, 'reject']);
    });

    // Scrapers financieros de proveedores (completamente separados de conexiones de catálogo)
    Route::prefix('supplier-scrapers')->group(function () {
        Route::get('/{supplier}/{scraperKey}', [\App\Http\Controllers\Api\SupplierScraperController::class, 'show']);
        Route::post('/{supplier}/{scraperKey}', [\App\Http\Controllers\Api\SupplierScraperController::class, 'upsert']);
        Route::post('/{supplier}/mafarta/test-token', [\App\Http\Controllers\Api\SupplierScraperController::class, 'testMafartaToken']);
    });

    Route::prefix("suppliers/purchase-orders")->group(function () {
        Route::get("/stats", [PurchaseOrderController::class, "getStats"]);
        Route::post("/optimize-minimums", [PurchaseOrderController::class, "optimizeMinimums"]);
        Route::post("/finish-all", [PurchaseOrderController::class, "finishAll"]);
        Route::post("/{autoOrder}/confirm-sent", [PurchaseOrderController::class, "confirmSent"]);
        Route::post('/{autoOrder}/resend-ftp', [PurchaseOrderController::class, 'resendFtp']);
        Route::post('/{autoOrder}/finish', [PurchaseOrderController::class, 'finish']);
        Route::post("/{autoOrder}/revert-to-sent", [PurchaseOrderController::class, "revertToSent"]);
        Route::get("/", [PurchaseOrderController::class, "getPurchaseOrders"]);
        Route::get("/{autoOrder}/export", [PurchaseOrderController::class, "getExportData"]);
        Route::delete("/{autoOrder}", [PurchaseOrderController::class, "destroy"]);
        Route::put("/{autoOrder}", [PurchaseOrderController::class, "updateDetails"]);
        Route::get("/history", [PurchaseOrderController::class, "getPurchaseOrderHistory"]);
        Route::get("/{autoOrder}", [PurchaseOrderDetailController::class, "getPurchaseOrderDetails"]);
        Route::put("/details/update-status/{autoOrderDetail}", [PurchaseOrderDetailController::class, "updateDetailStatus"]);
        Route::delete("/details/{autoOrderDetail}", [PurchaseOrderDetailController::class, "destroy"]);
        Route::get("/history/{autoOrder}", [PurchaseOrderDetailController::class, "getPurchaseOrderDetailsHistory"]);
        Route::post("/{autoOrder}/reject-pending", [PurchaseOrderController::class, "rejectPendingDetails"]);
        Route::get("/{autoOrder}/check-best-prices", [PurchaseOrderController::class, "checkBestPrices"]);
        Route::post("/{autoOrder}/apply-best-prices", [PurchaseOrderController::class, "applyBestPrices"]);
    });

    Route::prefix("suppliers/purchase-orders-laboratory")->group(function () {
        Route::get("/stats", [\App\Http\Controllers\Api\PurchaseOrderByLaboratoryController::class, "getStats"]);
        Route::get("/", [\App\Http\Controllers\Api\PurchaseOrderByLaboratoryController::class, "getLaboratories"]);
        Route::get("/{laboratoryId}/details", [\App\Http\Controllers\Api\PurchaseOrderByLaboratoryController::class, "getDetails"]);
        Route::get("/{laboratoryId}/export", [\App\Http\Controllers\Api\PurchaseOrderByLaboratoryController::class, "getExportData"]);
    });

    Route::prefix("supplier-laboratories")->group(function () {
        Route::get("/{supplier}/discount-rules", [SupplierLaboratoryController::class, "getDiscountRules"]);
        Route::post("/{supplier}/discount-rules", [SupplierLaboratoryController::class, "storeDiscountRule"]);
    });

    // Asistente IA
    Route::prefix("suppliers-ia-order-assistant")->group(function () {
        Route::post("/filtrar-paginate", [SuppliersIaOrderAssistantController::class, "filtrarPaginate"]);
        Route::post("/stats", [SuppliersIaOrderAssistantController::class, "stats"]);
        Route::get("/products-without-supplier", [SuppliersIaOrderAssistantController::class, "getProductosMarcados"]);
        Route::post("/products-without-supplier/{id}/toggle-scarce", [SuppliersIaOrderAssistantController::class, "toggleScarce"]);
        Route::post("/direct-order", [SuppliersIaOrderAssistantController::class, "directOrder"]);
        Route::prefix("generate-order")->group(function () {
            Route::post("/creat", [SuppliersIaOrderAssistantController::class, "generarOrden"]);
            Route::post("/products-to-request", [SuppliersIaOrderAssistantController::class, "generateListProductoToRequest"]);
            Route::post("/products-without-supplier", [SuppliersIaOrderAssistantController::class, "consultarProductosSinProveedor"]);
            Route::post('/unique-opportunity-page', [SuppliersIaOrderAssistantController::class, 'getUniqueOpportunityPagination']);
            Route::post("/products-replenish-page", [SuppliersIaOrderAssistantController::class, "getReplenishPagination"]);
        });
        // Acciones Asistente IA
        Route::post("/add-to-order", [IaAssistantActionController::class, "addToOrder"]);
        Route::post("/add-multiple-to-order", [IaAssistantActionController::class, "addMultipleToOrder"]);
        Route::post("/products/{product}/ignore", [IaAssistantActionController::class, "ignore"]);
        Route::post("/products/{product}/update-manual-quantity", [IaAssistantActionController::class, "updateManualQuantity"]);
        Route::post("/products/{product}/update-barcode", [IaAssistantActionController::class, "updateBarcode"]);
        Route::post("/clear-ignored", [IaAssistantActionController::class, "clearIgnored"]);
        Route::get("/exportar-colombianos", [SuppliersIaOrderAssistantController::class, "exportarColombianos"]);
    });

    Route::prefix("suppliers-ia-assistant-report")->group(function () {
        Route::post('/filtrar-paginate', [SupplierIaAssistantReportController::class, 'filtrarPaginate']);
        Route::post('/filtrar-without-paginate', [SupplierIaAssistantReportController::class, 'filtrarWithoutPaginate']);
        Route::post('/stats', [SupplierIaAssistantReportController::class, 'stats']);
        Route::post('/exportar/excel', [SupplierIaAssistantReportController::class, 'exportarExcel']);
        Route::get('/consult-products', [SupplierIaAssistantReportController::class, 'consultProduct']);
        Route::post('/clear-ignore-until', [SupplierIaAssistantReportController::class, 'clearIgnoreUntil']);
    });

    // Rutas de feedback para el sistema de matching IA
    Route::prefix("supplier-ai-match")->group(function () {
        Route::post('/reject', [SupplierAiMatchController::class, 'reject']);
        Route::post('/accept', [SupplierAiMatchController::class, 'accept']);
    });

    // Rutas para configuración de automatización de pedidos (Auto-Replenishment)
    Route::apiResource('auto-replenishment-configs', AutoReplenishmentConfigController::class)->parameters([
        'auto-replenishment-configs' => 'config',
    ]);
    Route::post('auto-replenishment-configs/{config}/run', [AutoReplenishmentConfigController::class, 'run']);

    Route::prefix("market-opportunities")->group(function () {
        Route::get("/", [MarketOpportunityController::class, "index"]);
        Route::get("/export", [MarketOpportunityController::class, "export"]);
    });
    Route::prefix("bi")->group(function () {
        Route::get("/abc", [\App\Http\Controllers\Api\Bi\AbcReportController::class, "generateReport"]);
        Route::get("/abc/export", [\App\Http\Controllers\Api\Bi\AbcReportController::class, "export"]);
        Route::get("/sku-margin", [\App\Http\Controllers\Api\Bi\SkuReportController::class, "generateReport"]);
        Route::get("/sku-margin/export", [\App\Http\Controllers\Api\Bi\SkuReportController::class, "export"]);
        
        // BI: Foto Finish (Snapshots Históricos)
        Route::prefix('snapshots')->group(function () {
            Route::get('/', [\App\Http\Controllers\Api\Bi\InventorySnapshotController::class, 'index']);
            Route::post('/', [\App\Http\Controllers\Api\Bi\InventorySnapshotController::class, 'store']);
            Route::get('/{id}', [\App\Http\Controllers\Api\Bi\InventorySnapshotController::class, 'show']);
            Route::get('/{id}/audit', [\App\Http\Controllers\Api\Bi\InventorySnapshotController::class, 'auditModules']);
            Route::get('/{id}/export', [\App\Http\Controllers\Api\Bi\InventorySnapshotController::class, 'export']);
            Route::delete('/{id}', [\App\Http\Controllers\Api\Bi\InventorySnapshotController::class, 'destroy']);
        });
        
        // BI: Reportes de Productos
        Route::get("/products/dashboard", [\App\Http\Controllers\Api\Bi\ProductMasterReportController::class, "getDashboard"]);
        Route::get("/products/trends", [\App\Http\Controllers\Api\Bi\ProductMasterReportController::class, "getTrends"]);
        Route::get("/products/cross-selling", [\App\Http\Controllers\Api\Bi\ProductMasterReportController::class, "getCrossSelling"]);
        Route::get("/products/rankings", [\App\Http\Controllers\Api\Bi\ProductMasterReportController::class, "getRankings"]);

        // BI: Reportes de TPV
        Route::get("/pos/dashboard", [\App\Http\Controllers\Api\Bi\PosAnalyticsReportController::class, "index"]);

        // BI: Reportes de Laboratorios
        Route::prefix('laboratories')->group(function () {
            Route::get('/dashboard', [\App\Http\Controllers\Api\Bi\LaboratoryMasterReportController::class, 'index']);
            Route::get('/rankings', [\App\Http\Controllers\Api\Bi\LaboratoryMasterReportController::class, 'getRankings']);
            Route::get('/{id}/deep-dive', [\App\Http\Controllers\Api\Bi\LaboratoryMasterReportController::class, 'getDeepDive']);
            Route::get('/benchmarking', [\App\Http\Controllers\Api\Bi\LaboratoryMasterReportController::class, 'getBenchmarking']);
            Route::get('/catalogs', [\App\Http\Controllers\Api\Bi\LaboratoryMasterReportController::class, 'getFilterCatalogs']);
        });

        // Dashboard de Vencimientos
        Route::get("/expiry", [\App\Http\Controllers\Api\Bi\ExpiryReportController::class, "index"]);

        // Reporte de Devoluciones a Proveedores — canje preventivo por vencimiento 90 días
        Route::get("/supplier-returns", [\App\Http\Controllers\Api\Bi\SupplierReturnsController::class, "index"]);

        // Dashboard de Inventarios Cíclicos
        Route::get("/inventory-cyclic", [\App\Http\Controllers\Api\Bi\InventoryCyclicReportController::class, "index"]);

        // BI: Reportes de Descuentos y Promociones
        Route::get("/discounts/dashboard", [\App\Http\Controllers\Api\Bi\DiscountReportController::class, "dashboard"]);
        Route::get("/discounts/audit", [\App\Http\Controllers\Api\Bi\DiscountReportController::class, "audit"]);

        // BI: Analítica de Clientes (Lifecycle & RFM)
        Route::get("/customers/dashboard", [\App\Http\Controllers\Api\Bi\CustomerAnalyticsController::class, "index"]);

        // BI: Balanced Scorecard de Empleados (Talento & Productividad)
        Route::prefix('employees')->group(function () {
            Route::get('/dashboard', [\App\Http\Controllers\Api\Bi\EmployeeAnalyticsController::class, 'index']);
            Route::get('/compare', [\App\Http\Controllers\Api\Bi\EmployeeAnalyticsController::class, 'compare']);
            Route::get('/{id}/detail', [\App\Http\Controllers\Api\Bi\EmployeeAnalyticsController::class, 'detail']);
        });
    });
    
    Route::prefix("users")->group(function () {
        Route::get("/", [UserController::class, "getAll"]);
    });
    // Finanzas
    Route::prefix("finances")->group(function () {
        Route::get('/reports/abc-analysis', \App\Http\Controllers\Api\ProductAbcReportController::class);
        Route::prefix("profitability")->group(function () {
            Route::get("/", [ProfitabilityController::class, "consultOne"]);
            Route::get("/products", [ProfitabilityController::class, "getProductsForProfitability"]);
            Route::post("/store", [ProfitabilityController::class, "store"]);
            Route::get("/categories", [ProfitabilityController::class, "getCategoriesProfitability"]);
            Route::post("/categories", [ProfitabilityController::class, "upsertCategoryProfitability"]);
            Route::delete("/categories/{categoryId}", [ProfitabilityController::class, "deleteCategoryProfitability"]);
            Route::post("/{id}", [ProfitabilityController::class, "edit"]);
            Route::prefix("product")->group(function () {
                Route::post("/toggle-lock", [ProfitabilityController::class, "toggleLock"]);
                Route::get("/{id}", [ProfitabilityController::class, "getProduct"]);
                Route::post("/update", [ProfitabilityController::class, "editProfitabilityProduct"]);
                Route::post("/store", [ProfitabilityController::class, "storeProfitabilityProduct"]);
            });
        });
        Route::prefix("exchange-rates")->group(function () {
            Route::get("/", [ExchangeRateController::class, "consultAll"]);
            Route::get("/apiDollar", [ExchangeRateController::class, "apiDollar"]);
            Route::post("/store", [ExchangeRateController::class, "store"]);
            Route::get("/consultOneCOP", [ExchangeRateController::class, "consultOneCOP"]);
            Route::get("/consultOneBCV", [ExchangeRateController::class, "consultOneBCV"]);
            Route::get("/consultOneBINANCE", [ExchangeRateController::class, "consultOneBINANCE"]);
            Route::get("/consultOneEUR", [ExchangeRateController::class, "consultOneEUR"]);
            Route::get("/consultOneCOPC", [ExchangeRateController::class, "consultOneCOPC"]);
            Route::get("/consultOneBsCOP", [ExchangeRateController::class, "consultOneBsCOP"]);
            Route::get("/consultOneCOPS", [ExchangeRateController::class, "consultOneCOPS"]);
            Route::post("/updateBCVDollar", [ExchangeRateController::class, "updateBCVDollar"]);
        });

        // pending payments
        Route::prefix("pending-payments")->group(function () {
            Route::get('/credito-fiscal', [PendingPaymentsController::class, 'getCreditoFiscal']);
            Route::get("/", [PendingPaymentsController::class, "index"]);
            Route::get("/statistics", [PendingPaymentsController::class, "getStatistics"]);
            Route::get("/suppliers", [PendingPaymentsController::class, "getSuppliers"]);
            Route::get("/supplier/{supplierId}/invoices", [PendingPaymentsController::class, "getSupplierInvoices"]);
            Route::post("/process-payment", [PendingPaymentsController::class, "processPayment"]);
            Route::post("/upload-receipt", [PendingPaymentsController::class, "uploadReceipt"]);
            Route::post("/get-paid-amount", [PendingPaymentsController::class, "getPaidAmount"]);
            Route::get('expenses-history', [PendingPaymentsController::class, 'getExpensesHistory']);
            Route::patch('/invoices/{invoiceId}/update-date', [PendingPaymentsController::class, 'updatePaymentDate']);
            Route::patch('/invoices/{invoiceId}/mark-as-paid', [PendingPaymentsController::class, 'markAsPaidDirectly']);
            Route::post('/invoices/bulk-mark-as-paid', [PendingPaymentsController::class, 'bulkMarkAsPaid']);
            Route::post('/invoices/bulk-mark-as-pending', [PendingPaymentsController::class, 'bulkMarkAsPending']);
            Route::post('/resend-to-portal', [PendingPaymentsController::class, 'resendPaymentToPortal']);
            Route::post('/resend-email', [PendingPaymentsController::class, 'resendPaymentEmail']);
        });


        // ISSUE #3: Rutas para facturas indexadas
        Route::prefix("invoices")->group(function () {
            Route::put("/{invoiceId}/toggle-indexed", [PendingPaymentsController::class, "toggleIndexedStatus"]);
        });

        // payment history
        Route::prefix("payment-history")->group(function () {
            Route::get("/", [PendingPaymentsController::class, "getPaymentHistory"]);
        });

        Route::prefix('transactions')->group(function () {
            Route::get('', [TransactionController::class, 'getAll']);
            Route::get('/stats', [TransactionController::class, 'getByType']);
            Route::get('/wallets', [TransactionController::class, 'getWallets']);
            Route::get('/income-summary', [TransactionController::class, 'getIncomeSummary']);
            Route::get('/export/excel', [TransactionController::class, 'exportExcel']);
            Route::get('/cash-status', [TransactionController::class, 'getCashStatus']);
            Route::post('/adjustment', [TransactionController::class, 'adjustBalance']);
            Route::post('/transfer', [TransactionController::class, 'transferBetweenWallets']);
        });

        Route::prefix('payslips')->group(function () {
            Route::get('', [PayslipController::class, 'index']);
            Route::post('', [PayslipController::class, 'store']);
            Route::post('/regenerate-history', [PayslipController::class, 'regenerateHistory']);
            Route::put('/{payslip}/finalize', [PayslipController::class, 'finalize']);
            Route::put('/{payslip}/reopen', [PayslipController::class, 'reopen']);
            Route::delete('/{payslip}', [PayslipController::class, 'destroy']);
            Route::get('/{payslip}/download/excel', [PayslipController::class, 'downloadExcel']);
            Route::get('/{payslip}/download/pdf', [PayslipController::class, 'downloadPdf']);
            Route::get('/download-bulk-pdf', [PayslipController::class, 'downloadBulkPdf']);
            Route::get('/{payslip}/data/{type}', [PayslipController::class, 'getData']);
            Route::put('/{payslip}/vouchers', [PayslipController::class, 'updateVouchers']);
            Route::get('/{payslip}/employees/{employee}/vouchers', [PayslipController::class, 'getVouchers']);
        });

        Route::prefix('process-audits')->group(function () {
            Route::get('', [ProcessAuditController::class, 'index']);
            Route::post('', [ProcessAuditController::class, 'store']);
            Route::get('flows', [ProcessAuditController::class, 'indexFlows']);
            Route::post('flows', [ProcessAuditController::class, 'storeFlow']);
            Route::delete('flows/{id}', [ProcessAuditController::class, 'destroyFlow']);
        });

        Route::prefix("cash-closure")->group(function () {
            Route::get("/", [CashClosureController::class, "getCashClosure"]);
            Route::get('/closingHistory', [CashClosureController::class, 'getClosingHistory']);
            Route::post('/generate-pdf', [CashClosureController::class, 'generate'])->name('api.cashClosure.generatePdf');
            Route::post("/close", [CashClosureController::class, "closeCash"]);
            Route::get('/orders', [CashClosureController::class, 'getCashClosureOrders']);
            Route::get('/sales/summary', [CashClosureController::class, 'getSummarysales']);
            Route::get('/dailyCash', [CashClosureController::class, 'getDailyCashTable']);
            Route::get('/monthlyCash', [CashClosureController::class, 'getMonthlyCashTable']);
            Route::get('/sellerCash', [CashClosureController::class, 'getSellerCashTable']);
            Route::get('/sellers', [CashClosureController::class, 'getSellersWithClosures']);
            Route::get('/monthlyCashclosing', [CashClosureController::class, 'getmonthlyCashclosing']);
            Route::post('/downloadReport', [CashClosureController::class, 'downloadReport']);
            Route::post('/PrintReport', [CashClosureController::class, 'printdReport']);
            Route::get('/monthlyCashclosingAllSellers', [CashClosureController::class, 'getmonthlyCashclosingAllSellers']);
            Route::patch('/confirm-reference', [CashClosureController::class, 'confirmReference']);
            Route::patch('/update-blind-amounts', [CashClosureController::class, 'updateBlindAmounts']);
            Route::post('/mismatches/accept', [\App\Http\Controllers\Api\Finance\MismatchManagementController::class, 'acceptMismatch']);
            Route::get('/third-party-collections', [CashClosureController::class, 'getThirdPartyCollections']);
            Route::post('/third-party-collections', [CashClosureController::class, 'storeThirdPartyCollection']);
            Route::delete('/third-party-collections/{id}', [CashClosureController::class, 'deleteThirdPartyCollection']);
            Route::get('/download-pdf/{id}', [CashClosureController::class, 'downloadDirectPdf']);
            Route::patch('/{id}/closing-date', [CashClosureController::class, 'updateClosingDate']);
            Route::post('/{id}/fix-negative-usd', [CashClosureController::class, 'fixNegativeUsdClosing']);
            Route::post('/daily/generate-missing', [CashClosureController::class, 'generateMissingDailyClosures']);
            Route::post('/daily/{id}/fix-negative-usd', [CashClosureController::class, 'fixNegativeUsdDailyClosure']);
            Route::delete('/daily/{id}', [CashClosureController::class, 'deleteDailyClosure']);
            Route::get('/{id}', [CashClosureController::class, 'show']);
        });

        Route::prefix("expenses")->group(function () {
            Route::post("/", [ExpensesController::class, "filterWithoutPaginate"]);
            Route::post("/create-normal", [ExpensesController::class, "createExpense"]);
            //Route::post("/create-recurrence", [ExpensesController::class, "createExpenseRecurrente"]);
            Route::post("/edit/{id}", [ExpensesController::class, "editExpense"]);
            Route::post("/filter-paginate", [ExpensesController::class, "filterWithPaginate"]);
            Route::post("/stats", [ExpensesController::class, "getStats"]);
            Route::post("/exportar/excel", [ExpensesController::class, "exportExcel"]);
            Route::post("/change-status", [ExpensesController::class, "changeStatus"]);
            Route::post("/upload-file-invoice", [ExpensesController::class, "uploadFileInvoice"]);
            Route::prefix("category")->group(function () {
                Route::get("/", [ExpenseCategoryController::class, "getAll"]);
                Route::post("/", [ExpenseCategoryController::class, "store"]);
                Route::put("/{id}", [ExpenseCategoryController::class, "update"]);
                Route::delete("/{id}", [ExpenseCategoryController::class, "destroy"]);
            });
        });

        Route::prefix("fixed-expenses")->group(function () {
            Route::get("/", [FixedExpenseController::class, "index"]);
            Route::post("/", [FixedExpenseController::class, "store"]);
            Route::put("/{id}", [FixedExpenseController::class, "update"]);
            Route::delete("/{id}", [FixedExpenseController::class, "destroy"]);
            Route::patch("/{id}/toggle-active", [FixedExpenseController::class, "toggleActive"]);

            Route::get("/occurrences", [FixedExpenseController::class, "occurrences"]);
            Route::get("/occurrences/summary", [FixedExpenseController::class, "occurrencesSummary"]);
            Route::post("/occurrences/{id}/pay", [FixedExpenseController::class, "payOccurrence"]);
            Route::post("/occurrences/{id}/skip", [FixedExpenseController::class, "skipOccurrence"]);
            Route::post("/occurrences/generate", [FixedExpenseController::class, "generateOccurrences"]);
        });

        // Balance General
        Route::get("/balance-general", [App\Http\Controllers\Api\Accounting\BalanceController::class, "index"]);
    });
    Route::prefix('furniture')->name('furniture.')->controller(FurnitureController::class)->group(function () {
        Route::get('/value', 'getValue')->name('value');
        Route::get('/depreciation', 'getDepreciation')->name('depreciation');
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('/{furniture}', 'update')->name('update');
        Route::delete('/{furniture}', 'destroy')->name('delete');
    });

    Route::prefix('loans')->name('loans.')->controller(LoanController::class)->group(function () {
        Route::get('/balance', 'getBalance')->name('balance');
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/{loan}/payments', 'addPayment')->name('addPayment');
        Route::put('/{loan}', 'update')->name('update');
        Route::delete('/{loan}', 'destroy')->name('delete');
    });

    Route::prefix('cleaning-activities')->group(function () {
        Route::get('/', [CleaningActivityController::class, 'index']);
        Route::post('/', [CleaningActivityController::class, 'store']);
        Route::put('/{cleaningActivity}', [CleaningActivityController::class, 'update']);
        Route::delete('/{cleaningActivity}', [CleaningActivityController::class, 'destroy']);
    });

    // Rutas para gestión de laboratorios asignados a empleados
    Route::prefix('employee-laboratories')->group(function () {
        Route::get('/', [EmployeeLaboratoryController::class, 'index']);
        Route::post('/', [EmployeeLaboratoryController::class, 'store']);
        Route::delete('/{employee}/all', [EmployeeLaboratoryController::class, 'destroyAll']);
        Route::delete('/{employee}/{laboratoryId}', [EmployeeLaboratoryController::class, 'destroy']);
    });

    // Rutas para gestión de productos asignados a empleados
    Route::prefix('employee-products')->group(function () {
        Route::get('/', [EmployeeProductController::class, 'index']);
        Route::post('/', [EmployeeProductController::class, 'store']);
        Route::post('/assign-to-employees', [EmployeeProductController::class, 'assignToEmployees']);
        Route::delete('/{employee}/all', [EmployeeProductController::class, 'destroyAll']);
        Route::delete('/{employee}/{productId}', [EmployeeProductController::class, 'destroy']);
        Route::get('/stats', [EmployeeProductController::class, 'stats']);
    });
    Route::prefix('islr')->group(function () {
        Route::get('/summary', [IslrController::class, 'getIslrSummary']);
        Route::get('/gross-income', [IslrController::class, 'getGrossIncome']);
        Route::get('/deductions', [IslrController::class, 'getDeductions']);
        Route::get('/tax-unit', [IslrController::class, 'getTaxUnit']);
        Route::post('/tax-unit', [IslrController::class, 'updateTaxUnit']);

        // Rutas para Declaraciones ISLR
        Route::get('/declarations/latest', [IslrController::class, 'getLatestDeclaration']);
        Route::get('/declarations', [IslrController::class, 'getDeclaration']);
        Route::post('/declarations', [IslrController::class, 'createDeclaration']);
        Route::put('/declarations/{id}', [IslrController::class, 'updateDeclaration']);
        Route::delete('/declarations/{id}', [IslrController::class, 'deleteDeclaration']);
        Route::patch('/declarations/{id}/mark-paid', [IslrController::class, 'markAsPaid']);
        Route::patch('/declarations/{id}/mark-unpaid', [IslrController::class, 'markAsUnpaid']);
    });
    Route::prefix('employee-cleaning-activities')->group(function () {
        Route::get('/', [EmployeeCleaningActivityController::class, 'index']);
        Route::get('/assignments', [EmployeeCleaningActivityController::class, 'assignments']);
        Route::post('/', [EmployeeCleaningActivityController::class, 'store']);
        Route::delete('/{employee}/{activityId}', [EmployeeCleaningActivityController::class, 'destroy']);
        Route::patch('/{employee}/{activityId}/status', [EmployeeCleaningActivityController::class, 'updateStatus']);
        Route::get('/stats', [EmployeeCleaningActivityController::class, 'stats']);
    });


    Route::prefix('my-cleaning-activities')->group(function () {
        Route::get('/', [EmployeeCleaningActivityController::class, 'myActivities']);
        Route::post('/{executionId}/status', [EmployeeCleaningActivityController::class, 'updateMyActivityStatus']);
    });
    // Fiscal Printer Queue (Solicitado desde TPV/Admin)
    Route::prefix('fiscal')->group(function () {
        Route::post('/queue/{order}', [\App\Http\Controllers\Api\FiscalPrinterController::class, 'queue']);
        Route::post('/commands', [\App\Http\Controllers\Api\FiscalPrinterController::class, 'storeCommand']);
        Route::get('/invoices/lookup', [\App\Http\Controllers\Api\FiscalPrinterController::class, 'lookupInvoice']);
    });

    Route::prefix('retentions')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\RetentionController::class, 'index']);
        Route::get('/islr/next-number', [\App\Http\Controllers\Api\RetentionController::class, 'nextIslrNumber']);
        Route::post('/islr/generate', [\App\Http\Controllers\Api\RetentionController::class, 'generateIslr']);
        Route::post('/bulk-generate', [\App\Http\Controllers\Api\RetentionController::class, 'bulkGenerate']);
        Route::post('/batch-generate-all', [\App\Http\Controllers\Api\RetentionController::class, 'batchGenerateAll']);
        Route::post('/omit-until-date', [\App\Http\Controllers\Api\RetentionController::class, 'omitUntilDate']);
        Route::post('/restore-omitted', [\App\Http\Controllers\Api\RetentionController::class, 'restoreOmitted']);
        Route::get('/download', [\App\Http\Controllers\Api\RetentionController::class, 'downloadPdf']);
        Route::get('/{id}', [\App\Http\Controllers\Api\RetentionController::class, 'show']);
        Route::put('/{id}', [\App\Http\Controllers\Api\RetentionController::class, 'update']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\RetentionController::class, 'destroy']);
    });

    Route::prefix('fiscal-contributions')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\FiscalContributionController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\FiscalContributionController::class, 'store']);
        Route::put('/{id}', [\App\Http\Controllers\Api\FiscalContributionController::class, 'update']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\FiscalContributionController::class, 'destroy']);
        Route::post('/batch-import', [\App\Http\Controllers\Api\FiscalContributionController::class, 'batchImport']);
        Route::post('/parse-seniat', [\App\Http\Controllers\Api\FiscalContributionController::class, 'parseRawSeniat']);
        Route::patch('/{id}/toggle-payment', [\App\Http\Controllers\Api\FiscalContributionController::class, 'togglePayment']);
    });

    Route::prefix('purchase-books')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\PurchaseBookController::class, 'index']);
        Route::get('/search-invoices', [\App\Http\Controllers\Api\PurchaseBookController::class, 'searchInvoices']);
        Route::post('/generate-period', [\App\Http\Controllers\Api\PurchaseBookController::class, 'generatePeriod']);
        Route::get('/{id}', [\App\Http\Controllers\Api\PurchaseBookController::class, 'show']);
        Route::post('/{id}/sync', [\App\Http\Controllers\Api\PurchaseBookController::class, 'sync']);
        Route::post('/{id}/entries', [\App\Http\Controllers\Api\PurchaseBookController::class, 'storeEntry']);
        Route::put('/{id}/entries/{entryId}', [\App\Http\Controllers\Api\PurchaseBookController::class, 'updateEntry']);
        Route::delete('/{id}/entries/{entryId}', [\App\Http\Controllers\Api\PurchaseBookController::class, 'destroyEntry']);
        Route::post('/{id}/close', [\App\Http\Controllers\Api\PurchaseBookController::class, 'close']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\PurchaseBookController::class, 'destroy']);
        Route::get('/{id}/export/excel', [\App\Http\Controllers\Api\PurchaseBookController::class, 'exportExcel']);
        Route::get('/{id}/export/pdf', [\App\Http\Controllers\Api\PurchaseBookController::class, 'exportPdf']);
    });

    Route::prefix('sales-books')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\SalesBookController::class, 'index']);
        Route::get('/search-z-reports', [\App\Http\Controllers\Api\SalesBookController::class, 'searchZReports']);
        Route::post('/generate-period', [\App\Http\Controllers\Api\SalesBookController::class, 'generatePeriod']);
        Route::get('/{id}', [\App\Http\Controllers\Api\SalesBookController::class, 'show']);
        Route::post('/{id}/sync', [\App\Http\Controllers\Api\SalesBookController::class, 'sync']);
        Route::post('/{id}/entries', [\App\Http\Controllers\Api\SalesBookController::class, 'storeEntry']);
        Route::put('/{id}/entries/{entryId}', [\App\Http\Controllers\Api\SalesBookController::class, 'updateEntry']);
        Route::delete('/{id}/entries/{entryId}', [\App\Http\Controllers\Api\SalesBookController::class, 'destroyEntry']);
        Route::post('/{id}/close', [\App\Http\Controllers\Api\SalesBookController::class, 'close']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\SalesBookController::class, 'destroy']);
        Route::get('/{id}/export/excel', [\App\Http\Controllers\Api\SalesBookController::class, 'exportExcel']);
        Route::get('/{id}/export/pdf', [\App\Http\Controllers\Api\SalesBookController::class, 'exportPdf']);
    });

    Route::prefix('inventory-books')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\InventoryBookController::class, 'index']);
        Route::post('/generate-period', [\App\Http\Controllers\Api\InventoryBookController::class, 'generatePeriod']);
        Route::post('/import-base', [\App\Http\Controllers\Api\InventoryBookController::class, 'importBase']);
        Route::post('/recalculate-cascade', [\App\Http\Controllers\Api\InventoryBookController::class, 'recalculateCascade']);
        Route::get('/{id}', [\App\Http\Controllers\Api\InventoryBookController::class, 'show']);
        Route::post('/{id}/sync', [\App\Http\Controllers\Api\InventoryBookController::class, 'sync']);
        Route::put('/{id}/entries/{entryId}', [\App\Http\Controllers\Api\InventoryBookController::class, 'updateEntry']);
        Route::post('/{id}/toggle-adjustments', [\App\Http\Controllers\Api\InventoryBookController::class, 'toggleAdjustments']);
        Route::post('/{id}/close', [\App\Http\Controllers\Api\InventoryBookController::class, 'close']);
        Route::post('/{id}/reopen', [\App\Http\Controllers\Api\InventoryBookController::class, 'reopen']);
        Route::delete('/{id}', [\App\Http\Controllers\Api\InventoryBookController::class, 'destroy']);
        Route::get('/{id}/export/excel', [\App\Http\Controllers\Api\InventoryBookController::class, 'exportExcel']);
        Route::get('/{id}/export/pdf', [\App\Http\Controllers\Api\InventoryBookController::class, 'exportPdf']);
        Route::get('/{id}/export/acta-desincorporacion', [\App\Http\Controllers\Api\InventoryBookController::class, 'exportWithdrawalActPdf']);
    });

    Route::prefix('vat-retention-books')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'index']);
        Route::post('/generate-period', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'generatePeriod']);
        Route::get('/{id}', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'show']);
        Route::post('/{id}/sync', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'sync']);
        Route::put('/{id}/entries/{entryId}', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'updateEntry']);
        Route::post('/{id}/close', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'close']);
        Route::post('/{id}/reopen', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'reopen']);
        Route::get('/{id}/export/txt', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'exportTxt']);
        Route::get('/{id}/export/excel', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'exportExcel']);
        Route::get('/{id}/export/pdf', [\App\Http\Controllers\Api\VatRetentionBookController::class, 'exportPdf']);
    });
});


Route::prefix('supervisor')->group(function () {
    Route::get('/cleaning-executions', [EmployeeCleaningActivityController::class, 'supervisorExecutions']);
    Route::get('/cleaning-executions/stats', [EmployeeCleaningActivityController::class, 'supervisorStats']);
    Route::post('/cleaning-executions/{executionId}/approve', [EmployeeCleaningActivityController::class, 'approveExecution']);
    Route::post('/cleaning-executions/{executionId}/reject', [EmployeeCleaningActivityController::class, 'rejectExecution']);
    Route::post('/cleaning-executions/{executionId}/cancel', [EmployeeCleaningActivityController::class, 'cancelExecution']);
});

// Rutas administrativas centrales protegidas con Sanctum + contexto Maestro (is_master / central_domains) + Policies.
// Excepciones públicas documentadas para clientes remotos y webhooks:
// - POST /api/public/licenses/verify (validación de llave de licencia por instancias remotas/híbridas)
// - GET  /api/public/saas/plans (catálogo público de planes para landings/portales)
// - GET  /api/public/saas/tenants/{tenantId}/report-cash-payment (webhook firmado temporalmente vía URL::temporarySignedRoute)
// - /api/my-subscription/* (portal autenticado del tenant cliente, opera en su propio contexto)
Route::get('central/suppliers-audit', [\App\Http\Controllers\Api\Central\SupplierTenantAuditController::class, 'index'])
    ->middleware(['auth:sanctum', 'master_context', 'throttle:api', 'can:auditSuppliers,App\Models\Tenant']);

Route::prefix('central/tenants')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'index'])
        ->middleware('can:viewAny,App\Models\Tenant');
    Route::post('/', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'store'])
        ->middleware('can:create,App\Models\Tenant');
    Route::post('/external', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'storeExternal'])
        ->middleware('can:create,App\Models\Tenant');
    Route::post('/link', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'link'])
        ->middleware('can:create,App\Models\Tenant');
    Route::patch('/{id}/billing', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'updateBilling'])
        ->middleware('can:update,App\Models\Tenant');
    Route::patch('/{id}/demo', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'toggleDemo'])
        ->middleware('can:update,App\Models\Tenant');
    Route::patch('/{id}/inventory-count', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'toggleInventoryCount'])
        ->middleware('can:update,App\Models\Tenant');
    Route::post('/{id}/logo', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'uploadLogo'])
        ->middleware('can:update,App\Models\Tenant');
    Route::delete('/{id}/logo', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'deleteLogo'])
        ->middleware('can:update,App\Models\Tenant');
    Route::patch('/{tenantId}/status', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'toggleStatus'])
        ->middleware('can:changeStatus,App\Models\SaasSubscription');
    Route::post('/{tenantId}/regenerate-key', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'regenerateKey'])
        ->middleware('can:update,App\Models\SaasSubscription');
    Route::post('/{tenantId}/send-billing-email', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'sendBillingEmail'])
        ->middleware('can:sendBillingEmail,App\Models\SaasSubscription');
    Route::post('/{tenantId}/send-founder-plan-email', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'sendFounderPlanEmail'])
        ->middleware('can:sendBillingEmail,App\Models\SaasSubscription');
    Route::post('/{id}/domains', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'addDomain'])
        ->middleware('can:manageDomains,App\Models\Tenant');
    Route::post('/{id}/replicate-demo', [\App\Http\Controllers\Api\DemoSyncController::class, 'replicateDemoTenant'])
        ->middleware('can:replicateDemo,App\Models\Tenant');
    Route::delete('/{id}/domains/{domainId}', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'removeDomain'])
        ->middleware('can:manageDomains,App\Models\Tenant');
    Route::delete('/{id}', [\App\Http\Controllers\Api\Central\TenantManagementController::class, 'destroy'])
        ->middleware('can:delete,App\Models\Tenant');
});

// Rutas del Administrador de Suscripciones SaaS & Licencias
Route::prefix('central/saas')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/metrics', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'metrics'])
        ->middleware('can:viewAny,App\Models\SaasSubscription');
    Route::get('/plans', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'plans'])
        ->middleware('can:viewAny,App\Models\SaasSubscription');
    Route::post('/plans', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'storePlan'])
        ->middleware('can:managePlans,App\Models\SaasSubscription');
    Route::put('/plans/{id}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'updatePlan'])
        ->middleware('can:managePlans,App\Models\SaasSubscription');
    Route::delete('/plans/{id}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'destroyPlan'])
        ->middleware('can:managePlans,App\Models\SaasSubscription');
    Route::get('/payments', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'payments'])
        ->middleware('can:viewAny,App\Models\SaasSubscription');
    Route::post('/payments', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'storePayment'])
        ->middleware('can:managePayments,App\Models\SaasSubscription');
    Route::put('/payments/{paymentId}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'updatePayment'])
        ->middleware('can:managePayments,App\Models\SaasSubscription');
    Route::delete('/payments/{paymentId}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'destroyPayment'])
        ->middleware('can:deletePayment,App\Models\SaasSubscription');
    Route::post('/payments/{paymentId}/approve', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'approvePayment'])
        ->middleware('can:managePayments,App\Models\SaasSubscription');
    Route::post('/payments/{paymentId}/reject', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'rejectPayment'])
        ->middleware('can:managePayments,App\Models\SaasSubscription');
    Route::get('/settings', [\App\Http\Controllers\Api\Central\SaasSettingsController::class, 'show'])
        ->middleware('can:view,App\Models\SaasSetting');
    Route::put('/settings', [\App\Http\Controllers\Api\Central\SaasSettingsController::class, 'update'])
        ->middleware('can:update,App\Models\SaasSetting');
    Route::patch('/settings', [\App\Http\Controllers\Api\Central\SaasSettingsController::class, 'update'])
        ->middleware('can:update,App\Models\SaasSetting');
    Route::get('/payments/{id}/proof', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'paymentProof'])
        ->whereNumber('id');
    Route::post('/process-expirations', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'processExpirations'])
        ->middleware('can:processExpirations,App\Models\SaasSubscription');

    // Rutas de Growth & Meta Ads (solo lectura sobre Graph API / MCP)
    Route::prefix('growth')->group(function () {
        Route::get('/metrics', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'metrics'])
            ->middleware('can:viewAny,App\Models\SaasMetaAdMetric');
        Route::post('/sync-meta-ads', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'syncMetaAds'])
            ->middleware('can:sync,App\Models\SaasMetaAdMetric');
        Route::get('/mcp/snapshot', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'mcpSnapshot'])
            ->middleware('can:viewAny,App\Models\SaasMetaAdMetric');
    });
});

// Rutas de Vendedores y Asignación de Cartera SaaS (protegidas con Sanctum + contexto Maestro + SaasSellerPolicy)
Route::prefix('central/saas/sellers')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'index'])
        ->middleware('can:viewAny,App\Models\SaasSeller');
    Route::get('/me', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'me'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/me/summary', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'meSummary'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/me/portfolio', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'mePortfolio'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/me/invoices', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'meInvoices'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/me/payments', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'mePayments'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/me/route-logs', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'meRouteLogs'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/me/wallet', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'meWallet'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::post('/me/route-logs', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'storeMeRouteLog'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::post('/me/route-logs/visits', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'storeMeRouteVisit'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::delete('/me/route-logs/visits/{visitId}', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'destroyMeRouteVisit'])
        ->whereNumber('visitId')
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/route-logs', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'adminRouteLogs'])
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::patch('/route-logs/{id}/validate', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'validateRouteLog'])
        ->whereNumber('id')
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::post('/me/report-payment', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'meReportPayment'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/available-users', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'availableUsers'])
        ->middleware('can:manageAccess,App\Models\SaasSeller');
    Route::get('/compensation-rules', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'getGlobalCompensationRules'])
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::put('/compensation-rules', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'updateGlobalCompensationRules'])
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::get('/assignments', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'assignmentHistory'])
        ->middleware('can:viewAny,App\Models\SaasSeller');
    Route::get('/payouts', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'allPayouts'])
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::post('/commissions/generate-pending', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'generatePendingCommissions'])
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::post('/assign-tenant', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'assignTenant'])
        ->middleware('can:assignTenant,App\Models\SaasSeller');
    Route::get('/{id}', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'show'])
        ->whereNumber('id')
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/{id}/portfolio', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'portfolio'])
        ->whereNumber('id')
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/{id}/compensation', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'compensationSummary'])
        ->whereNumber('id')
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/{id}/pending-commissions', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'pendingCommissions'])
        ->whereNumber('id')
        ->middleware('can:viewSelf,App\Models\SaasSeller');
    Route::get('/{id}/payouts', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'payouts'])
        ->whereNumber('id')
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::post('/{id}/payouts', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'storePayout'])
        ->whereNumber('id')
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::delete('/{id}/payouts/{payoutId}', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'destroyPayout'])
        ->whereNumber('id')
        ->whereNumber('payoutId')
        ->middleware('can:manageCompensation,App\Models\SaasSeller');
    Route::post('/{id}/reset-access-password', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'resetAccessPassword'])
        ->whereNumber('id')
        ->middleware('can:manageAccess,App\Models\SaasSeller');
    Route::post('/', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'store'])
        ->middleware('can:create,App\Models\SaasSeller');
    Route::put('/{id}', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'update'])
        ->whereNumber('id')
        ->middleware('can:update,App\Models\SaasSeller');
    Route::delete('/{id}', [\App\Http\Controllers\Api\Central\SaasSellerController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('can:delete,App\Models\SaasSeller');
});

// Rutas de Potenciales Clientes (Leads) SaaS (protegidas con Sanctum + contexto Maestro + SaasLeadPolicy)
Route::prefix('central/saas/leads')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'index'])
        ->middleware('can:viewAny,App\Models\SaasLead');
    Route::get('/export', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'export'])
        ->middleware('can:export,App\Models\SaasLead');
    Route::post('/import-json', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'importJson'])
        ->middleware('can:import,App\Models\SaasLead');
    Route::post('/sync-states', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'syncStates'])
        ->middleware('can:import,App\Models\SaasLead');
    Route::post('/', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'store'])
        ->middleware('can:create,App\Models\SaasLead');
    Route::put('/{id}', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'update'])
        ->whereNumber('id')
        ->middleware('can:update,App\Models\SaasLead');
    Route::patch('/{id}/quick-update', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'quickUpdate'])
        ->whereNumber('id')
        ->middleware('can:update,App\Models\SaasLead');
    Route::get('/cities', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'cities'])
        ->middleware('can:viewAny,App\Models\SaasLead');
    Route::post('/{id}/notes', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'addNote'])
        ->whereNumber('id')
        ->middleware('can:update,App\Models\SaasLead');
    Route::delete('/{id}', [\App\Http\Controllers\Api\Central\SaasLeadController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('can:delete,App\Models\SaasLead');
});

// Rutas de Hoja de Ruta (Roadmap) SaaS por usuario (protegidas con Sanctum + contexto Maestro + SaasRoadmapPolicy)
Route::prefix('central/saas/roadmaps')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'index'])
        ->middleware('can:viewAny,App\Models\SaasRoadmap');
    Route::get('/assignable-users', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'assignableUsers'])
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::get('/{id}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'show'])
        ->whereNumber('id')
        ->middleware('can:viewAny,App\Models\SaasRoadmap');
    Route::post('/', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'store'])
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::put('/{id}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'update'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::delete('/{id}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::put('/{id}/users', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'syncUsers'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::post('/{id}/duplicate', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'duplicate'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::post('/{roadmapId}/phases', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'storePhase'])
        ->whereNumber('roadmapId')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::put('/phases/{phaseId}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'updatePhase'])
        ->whereNumber('phaseId')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::delete('/phases/{phaseId}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'destroyPhase'])
        ->whereNumber('phaseId')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::post('/phases/{phaseId}/tasks', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'storeTask'])
        ->whereNumber('phaseId')
        ->middleware('can:manage,App\Models\SaasRoadmap');
    Route::put('/tasks/{taskId}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'updateTask'])
        ->whereNumber('taskId')
        ->middleware('can:viewAny,App\Models\SaasRoadmap');
    Route::patch('/tasks/{taskId}/move', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'moveTask'])
        ->whereNumber('taskId')
        ->middleware('can:viewAny,App\Models\SaasRoadmap');
    Route::delete('/tasks/{taskId}', [\App\Http\Controllers\Api\Central\SaasRoadmapController::class, 'destroyTask'])
        ->whereNumber('taskId')
        ->middleware('can:manage,App\Models\SaasRoadmap');
});

// Rutas de Plantillas / Guiones de WhatsApp SaaS (protegidas con Sanctum + contexto Maestro + SaasSalesScriptPolicy)
Route::prefix('central/saas/sales-scripts')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\SaasSalesScriptController::class, 'index'])
        ->middleware('can:viewAny,App\Models\SaasSalesScript');
    Route::post('/', [\App\Http\Controllers\Api\Central\SaasSalesScriptController::class, 'store'])
        ->middleware('can:manage,App\Models\SaasSalesScript');
    Route::put('/{id}', [\App\Http\Controllers\Api\Central\SaasSalesScriptController::class, 'update'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasSalesScript');
    Route::delete('/{id}', [\App\Http\Controllers\Api\Central\SaasSalesScriptController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasSalesScript');
});

// Rutas de edición/consulta de Licencias SaaS por tenant (protegidas con Sanctum + contexto Maestro + SaasSubscriptionPolicy)
Route::prefix('central/saas/subscriptions')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/{tenantId}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'showSubscription'])
        ->middleware('can:view,App\Models\SaasSubscription');
    Route::put('/{tenantId}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'updateSubscription'])
        ->middleware('can:update,App\Models\SaasSubscription');
    Route::patch('/{tenantId}', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'updateSubscription'])
        ->middleware('can:update,App\Models\SaasSubscription');
});

// Rutas de Facturación e Historial de Pagos SaaS (protegidas con Sanctum + contexto Maestro + SaasInvoicePolicy)
Route::prefix('central/saas/invoices')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'index'])
        ->middleware('can:viewAny,App\Models\SaasInvoice');
    Route::get('/metrics', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'metrics'])
        ->middleware('can:viewAny,App\Models\SaasInvoice');
    Route::get('/payments', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'payments'])
        ->middleware('can:viewAny,App\Models\SaasInvoice');
    Route::get('/{id}', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'show'])
        ->whereNumber('id')
        ->middleware('can:view,App\Models\SaasInvoice');
    Route::post('/', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'store'])
        ->middleware('can:create,App\Models\SaasInvoice');
    Route::post('/generate-recurring', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'generateRecurring'])
        ->middleware('can:create,App\Models\SaasInvoice');
    Route::post('/fix-due-dates', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'fixDueDates'])
        ->middleware('can:update,App\Models\SaasInvoice');
    Route::post('/from-subscription/{tenantOrSubscription}', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'storeFromSubscription'])
        ->middleware('can:create,App\Models\SaasInvoice');
    Route::post('/{id}/void', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'void'])
        ->whereNumber('id')
        ->middleware('can:void,App\Models\SaasInvoice');
    Route::post('/{id}/mark-reference-paid', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'markReferencePaid'])
        ->whereNumber('id')
        ->middleware('can:update,App\Models\SaasInvoice');
    Route::post('/{id}/recalculate', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'recalculate'])
        ->whereNumber('id')
        ->middleware('can:update,App\Models\SaasInvoice');
    Route::post('/{id}/payments', [\App\Http\Controllers\Api\Central\SaasInvoiceController::class, 'storePayment'])
        ->whereNumber('id')
        ->middleware('can:registerPayment,App\Models\SaasInvoice');
});

// Rutas de Growth & Control Comercial SaaS (exclusivo de saas_admin en contexto maestro)
Route::prefix('central/saas/growth')->middleware(['auth:sanctum', 'master_context', 'throttle:api'])->group(function () {
    Route::get('/prospects', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'prospects'])
        ->middleware('can:view,App\Models\SaasRock');
    Route::post('/prospects/check-protection', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'checkProspectProtection'])
        ->middleware('can:view,App\Models\SaasRock');
    Route::post('/prospects', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'storeProspect'])
        ->middleware('can:manage,App\Models\SaasRock');
    Route::put('/prospects/{id}', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'updateProspect'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRock');

    Route::get('/settlements', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'settlement'])
        ->middleware('can:view,App\Models\SaasRock');

    Route::get('/scorecard', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'scorecard'])
        ->middleware('can:view,App\Models\SaasScorecardTarget');
    Route::put('/scorecard/targets/{metricKey}', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'updateScorecardTarget'])
        ->middleware('can:manage,App\Models\SaasScorecardTarget');

    Route::get('/rocks', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'rocks'])
        ->middleware('can:view,App\Models\SaasRock');
    Route::post('/rocks', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'storeRock'])
        ->middleware('can:manage,App\Models\SaasRock');
    Route::put('/rocks/{id}', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'updateRock'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRock');
    Route::delete('/rocks/{id}', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'destroyRock'])
        ->whereNumber('id')
        ->middleware('can:manage,App\Models\SaasRock');

    Route::get('/forecast', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'forecast'])
        ->middleware('can:view,App\Models\SaasMonthlySnapshot');
    Route::post('/forecast/close-snapshot', [\App\Http\Controllers\Api\Central\SaasGrowthController::class, 'closeSnapshot'])
        ->middleware('can:manage,App\Models\SaasMonthlySnapshot');

    // Configuración encriptada de credenciales Meta Ads & Meta MCP (solo saas_admin)
    Route::get('/meta-integration', [\App\Http\Controllers\Api\Central\SaasMetaIntegrationController::class, 'show'])
        ->middleware('can:view,App\Models\SaasMetaIntegration');
    Route::put('/meta-integration', [\App\Http\Controllers\Api\Central\SaasMetaIntegrationController::class, 'update'])
        ->middleware('can:update,App\Models\SaasMetaIntegration');
    Route::post('/meta-integration/test', [\App\Http\Controllers\Api\Central\SaasMetaIntegrationController::class, 'test'])
        ->middleware('can:test,App\Models\SaasMetaIntegration');

    // Configuración encriptada de Google Maps Platform (solo saas_admin)
    Route::get('/google-maps-integration', [\App\Http\Controllers\Api\Central\SaasGoogleMapsIntegrationController::class, 'show'])
        ->middleware('can:view,App\Models\SaasGoogleMapsIntegration');
    Route::put('/google-maps-integration', [\App\Http\Controllers\Api\Central\SaasGoogleMapsIntegrationController::class, 'update'])
        ->middleware('can:update,App\Models\SaasGoogleMapsIntegration');
    Route::post('/google-maps-integration/test', [\App\Http\Controllers\Api\Central\SaasGoogleMapsIntegrationController::class, 'test'])
        ->middleware('can:test,App\Models\SaasGoogleMapsIntegration');

    // Prospección por ciudad, pines de leads y planificador de rutas Google Maps (solo saas_admin)
    Route::prefix('maps')->group(function () {
        Route::get('/config', [\App\Http\Controllers\Api\Central\SaasGoogleMapsIntegrationController::class, 'mapConfig'])
            ->middleware('can:view,App\Models\SaasGoogleMapsIntegration');
        Route::get('/places/search', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'searchPlaces'])
            ->middleware('can:viewAny,App\Models\SaasVisitRoute');
        Route::get('/cities/autocomplete', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'autocompleteCities'])
            ->middleware('can:viewAny,App\Models\SaasVisitRoute');
        Route::post('/places/import-lead', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'importPlaceAsLead'])
            ->middleware('can:manage,App\Models\SaasVisitRoute');

        Route::get('/leads-pins', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'leadsPins'])
            ->middleware('can:viewAny,App\Models\SaasVisitRoute');
        Route::get('/audit', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'auditLocations'])
            ->middleware('can:viewAny,App\Models\SaasVisitRoute');
        Route::post('/leads/{id}/geocode', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'geocodeLead'])
            ->whereNumber('id')
            ->middleware('can:manage,App\Models\SaasVisitRoute');
        Route::put('/leads/{id}/location', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'updateLeadLocation'])
            ->whereNumber('id')
            ->middleware('can:manage,App\Models\SaasVisitRoute');

        Route::get('/routes', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'index'])
            ->middleware('can:viewAny,App\Models\SaasVisitRoute');
        Route::post('/routes', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'store'])
            ->middleware('can:manage,App\Models\SaasVisitRoute');
        Route::get('/routes/{id}', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'show'])
            ->whereNumber('id')
            ->middleware('can:view,App\Models\SaasVisitRoute');
        Route::put('/routes/{id}', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'update'])
            ->whereNumber('id')
            ->middleware('can:manage,App\Models\SaasVisitRoute');
        Route::delete('/routes/{id}', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'destroy'])
            ->whereNumber('id')
            ->middleware('can:manage,App\Models\SaasVisitRoute');
        Route::post('/routes/{id}/optimize', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'optimize'])
            ->whereNumber('id')
            ->middleware('can:manage,App\Models\SaasVisitRoute');
        Route::post('/routes/{id}/stops/{stopId}/check-in', [\App\Http\Controllers\Api\Central\SaasVisitRouteController::class, 'checkIn'])
            ->whereNumber('id')
            ->whereNumber('stopId')
            ->middleware('can:manage,App\Models\SaasVisitRoute');
    });
});

// Portal de Suscripción del Cliente (Tenant)
Route::prefix('my-subscription')->middleware(['auth:sanctum'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'mySubscription']);
    Route::post('/report-payment', [\App\Http\Controllers\Api\Central\SaasSubscriptionController::class, 'reportMyPayment']);
});

// Rutas de Gestión de Sucursales (Multi-Sede)
Route::prefix('branches')->middleware(['auth:sanctum'])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\Branches\BranchManagementController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\Api\Branches\BranchManagementController::class, 'store']);
    Route::put('/{branchId}', [\App\Http\Controllers\Api\Branches\BranchManagementController::class, 'update']);
    Route::post('/{branchId}/toggle-active', [\App\Http\Controllers\Api\Branches\BranchManagementController::class, 'toggleActive']);
});

// Rutas Públicas de Menú QR en Mesa (Fase 5)
Route::prefix('public/restaurant/qr')->group(function () {
    Route::get('table/{token}', [\App\Http\Controllers\Api\Restaurant\QrTableOrderController::class, 'showTable']);
    Route::post('table/{token}/order', [\App\Http\Controllers\Api\Restaurant\QrTableOrderController::class, 'submitOrder']);
    Route::post('table/{token}/assistance', [\App\Http\Controllers\Api\Restaurant\QrTableOrderController::class, 'requestAssistance']);
});


