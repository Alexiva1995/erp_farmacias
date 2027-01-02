<?php

use App\Jobs\ExecuteRecurringExpensesJob;
use App\Jobs\GeneratePayslipJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('master-catalog:init {--source-db= : Base de datos origen alternativa} {--source-user= : Usuario MySQL opcional} {--source-pass= : Contraseña MySQL opcional} {--clean : Vaciar las tablas del maestro antes de importar}', function () {
    $this->call(\App\Console\Commands\InitMasterCatalogCommand::class, [
        '--source-db'   => $this->option('source-db'),
        '--source-user' => $this->option('source-user'),
        '--source-pass' => $this->option('source-pass'),
        '--clean'       => $this->option('clean'),
    ]);
})->purpose('Unifica en tovaerp_master los catálogos de la central y TODOS los tenants, y homologa todos los IDs y llaves foráneas en cascada');

// Detectar si la conexión principal apunta a la BD Maestra (sin tablas operativas de tenant)
$isMasterOnlyDb = false;
try {
    $defaultConn = (string) config('database.default', 'mysql');
    $defaultDb = (string) config("database.connections.{$defaultConn}.database", '');
    $masterDb = (string) config('database.connections.master_catalog.database', 'tovaerp_master');
    $isMasterOnlyDb = ($defaultDb !== '' && $masterDb !== '' && strtolower($defaultDb) === strtolower($masterDb))
        || !\Illuminate\Support\Facades\Schema::connection($defaultConn)->hasTable('product_lots');
} catch (\Throwable) {
    $isMasterOnlyDb = false;
}

// Helper para ejecutar comandos en BD operativa (si no es master-only) y en tenants registrados
$hasTenantsCached = null;
$scheduleTenantAware = function (string $command, callable $scheduleConfig) use (&$hasTenantsCached, $isMasterOnlyDb) {
    // 1. Solo registrar en la BD principal si posee esquema operativo de tenant
    if (!$isMasterOnlyDb) {
        $scheduleConfig(Schedule::command($command));
    }

    // 2. Si el comando 'tenants:run' existe y hay tenants en BD, programar para tenants
    // Nota: NUNCA llamar Artisan::all() dentro de routes/console.php porque provoca recursión infinita en Kernel::discoverCommands()
    try {
        if ($hasTenantsCached === null) {
            $hasTenantsCached = class_exists(\Stancl\Tenancy\Database\Models\Tenant::class)
                && class_exists(\Stancl\Tenancy\Commands\Run::class)
                && \Illuminate\Support\Facades\Schema::hasTable('tenants')
                && \Stancl\Tenancy\Database\Models\Tenant::exists();
        }

        if ($hasTenantsCached) {
            $scheduleConfig(Schedule::command("tenants:run {$command}"));
        }
    } catch (\Throwable) {
        $hasTenantsCached = false;
    }
};

$scheduleTenantAware('inventory:calculate-quiebres', fn ($event) => $event->dailyAt('01:30')->withoutOverlapping());
$scheduleTenantAware('app:update-exchange-rate', fn ($event) => $event->dailyAt('00:10'));
$scheduleTenantAware('app:generate-fixed-expenses', fn ($event) => $event->dailyAt('00:30'));
$scheduleTenantAware('dishes:sync-costs-and-review', fn ($event) => $event->dailyAt('02:00'));
$scheduleTenantAware('app:fix-negative-usd-closings --include-open', function ($event) {
    $event->dailyAt('23:50')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[FixNegativeUsdClosings] Falló el saneamiento automático de cierres con saldos negativos.');
        });
});
$scheduleTenantAware('app:close-cash', fn ($event) => $event->dailyAt('23:55')->withoutOverlapping());
$scheduleTenantAware('app:fix-missing-daily-closures', function ($event) {
    $event->dailyAt('00:15')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[FixMissingDailyClosures] Falló el respaldo nocturno de cierres diarios pendientes.');
        });
});

// Tareas globales de catálogo maestro y SaaS central (siempre activas en master)
Schedule::command('products:ai-categorize')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->runInBackground();
Schedule::command('products:sync-farmatodo-images --limit=50')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Log::error('[FarmatodoImageSync] Falló el lote automático de imágenes cada 10 minutos.');
    });
Schedule::command('products:standardize-master-names --batch=20 --limit=60')
    ->everyThirtyMinutes()
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Log::error('[StandardizeMasterNames] Falló el lote automático de normalización de nombres cada 30 minutos.');
    });
Schedule::command('saas:send-overdue-billing-emails')->dailyAt('09:00')->withoutOverlapping();

// Sincronización diaria de métricas Meta Ads (solo lectura) para Growth & Control Comercial
Schedule::command('growth:sync-meta-ads --days=7')
    ->dailyAt('06:30')
    ->withoutOverlapping()
    ->runInBackground()
    ->onFailure(function () {
        \Log::error('[MetaAdsSync] Falló la sincronización diaria automática de Meta Ads.');
    });

// Tareas operativas exclusivas de BD tenant/standalone (no se ejecutan contra tovaerp_master)
if (!$isMasterOnlyDb) {
    Schedule::command('app:clear-expired-reservations')->everyMinute();
    Schedule::command('telegram:send-daily-reservations')->dailyAt('12:00');
    Schedule::command('telegram:send-upcoming-payments')->dailyAt('09:30');
    Schedule::job(new GeneratePayslipJob())->monthlyOn(15, '00:00');
    Schedule::job(new GeneratePayslipJob())->lastDayOfMonth('00:00');
    Schedule::command('app:execute-recurring-expenses')->daily();
    Schedule::command('cleaning:generate-executions --days=0')
        ->dailyAt('00:01')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('Fallo al generar ejecuciones de limpieza');
        });

    Schedule::command('fiscal:print-report-z')
        ->dailyAt('23:59')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[FiscalPrintZ] Falló la orden de impresión automática de Reporte Z a las 23:59');
        });

    Schedule::call(function () {
        $overdueExecutions = \App\Models\CleaningActivityExecution::whereIn('status', ['Pendiente', 'Vencida'])
            ->where('due_date', '<', now()->startOfDay())
            ->with('cleaningActivity')
            ->get();

        $renewedCount = 0;
        foreach ($overdueExecutions as $execution) {
            $activity = $execution->cleaningActivity;
            if (!$activity) continue;

            $newScheduled = now()->startOfDay();
            $dueDate = $newScheduled->copy();

            switch ($activity->frequency) {
                case 'Diaria': $dueDate->endOfDay(); break;
                case 'Semanal': $dueDate->endOfWeek(); break;
                case 'Bimestral': $dueDate->addMonths(2)->endOfMonth(); break;
                case 'Mensual': $dueDate->endOfMonth(); break;
                case 'Trimestral': $dueDate->addMonths(3)->endOfMonth(); break;
                case 'Semestral': $dueDate->addMonths(6)->endOfMonth(); break;
                case 'Anual': $dueDate->addYear()->endOfMonth(); break;
                default: $dueDate->addDays(7)->endOfDay(); break;
            }

            $execution->update([
                'scheduled_date' => $newScheduled->format('Y-m-d'),
                'due_date' => $dueDate->format('Y-m-d'),
                'status' => 'Pendiente',
                'updated_at' => now()
            ]);
        }
    })
        ->hourly()
        ->name('mark-overdue-executions')
        ->withoutOverlapping();

    Schedule::command('app:schedule-automatic-social-benefits')->dailyAt('06:00');
    Schedule::command('app:inventory-update-daily')->dailyAt('00:01')->onOneServer()->withoutOverlapping();
    Schedule::command('app:calculate-monthly-company-discount')->monthlyOn(1, '00:00');
    Schedule::command('app:calculate-product-sales-average')->dailyAt('02:00')->onOneServer()->withoutOverlapping();
    Schedule::command('app:classify-clients')->dailyAt('03:00')->withoutOverlapping();
    Schedule::command('app:close-monthly-performance')->monthlyOn(1, '00:05');
    Schedule::command('app:generate-inventory-snapshot')
        ->monthlyOn(1, '02:00')
        ->onOneServer()
        ->withoutOverlapping();
    Schedule::command('suppliers:evaluate')->dailyAt('01:00')->withoutOverlapping();
    Schedule::command('app:verify-clients-cne')->everyTwoHours()->withoutOverlapping();
    Schedule::command('app:apply-global-profitability')
        ->dailyAt('02:00')
        ->onOneServer()
        ->withoutOverlapping();

    // Reposición automática de inventario: cada config activa define su propio cron
    // Se lee de BD para registrar cada expresión cron de forma independiente
    try {
        $configs = \App\Models\AutoReplenishmentConfig::where('is_active', true)->get();
        foreach ($configs as $config) {
            Schedule::command("replenishment:run --config={$config->id}")
                ->cron($config->schedule_expression)
                ->withoutOverlapping()
                ->runInBackground()
                ->onFailure(function () use ($config) {
                    \Log::error("[AutoReplenishment] Fallo en config '{$config->name}'.");
                });
        }
    } catch (\Exception $e) {
        // Silenciar advertencia sin interrumpir si la tabla no existe aún (ej. migraciones iniciales)
        \Log::warning('[AutoReplenishment] No se pudo cargar configs: ' . $e->getMessage());
    }

    // Generación y apertura automática periódica de libros fiscales (Compras, Ventas e Inventario Art. 177)
    Schedule::call(function () {
        try {
            app(\App\Services\Fiscal\PurchaseBookService::class)->findOrCreateCurrentBook();
            app(\App\Services\Fiscal\SalesBookService::class)->findOrCreateCurrentBook();
            app(\App\Services\Fiscal\InventoryBookService::class)->findOrCreateCurrentBook();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[FiscalBooksAutoGenerate] Error generando libros del período: ' . $e->getMessage());
        }
    })
        ->dailyAt('00:05')
        ->name('generate-fiscal-books-current-period')
        ->withoutOverlapping();
}

$scheduleTenantAware('lots:consolidate-duplicates', function ($event) {
    $event->dailyAt('04:00')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[ConsolidateLots] Falló la consolidación automática de lotes duplicados a las 04:00 AM');
        });
});

$scheduleTenantAware('suppliers:update', function ($event) {
    $event->everySixHours()
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[SuppliersUpdate] Falló la actualización automática de listas de proveedores cada 6 horas');
        });
});

$scheduleTenantAware('dronena:sync-invoices', function ($event) {
    $event->dailyAt('04:00')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[DronenaSync] Falló la sincronización automática de facturas a las 04:00 AM');
        });
});

$scheduleTenantAware('drocerca:sync-invoices', function ($event) {
    $event->dailyAt('04:30')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[DrocercaSync] Falló la sincronización automática de facturas de Drocerca a las 04:30 AM');
        });
});

$scheduleTenantAware('drosymca:sync-invoices', function ($event) {
    $event->dailyAt('04:45')
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            \Log::error('[DrosymcaSync] Falló la sincronización automática de facturas de Drosymca a las 04:45 AM');
        });
});

$scheduleTenantAware('supplier:sync-email-catalogs', function ($event) {
    $event->hourly()
        ->withoutOverlapping()
        ->runInBackground()
        ->onFailure(function () {
            // Registrar solo advertencia si falló por credenciales ausentes o problemas transitorios
            \Log::warning('[EmailSupplierSync] Ocurrió un error o faltan credenciales en la sincronización horaria de catálogos desde Gmail');
        });
});

$scheduleTenantAware('suppliers:backfill-market-snapshots --weeks=1', function ($event) {
    $event->dailyAt('23:30')
        ->withoutOverlapping()
        ->runInBackground();
});

// Generación automática diaria de facturas SaaS pendientes (5 días antes del corte)
Schedule::command('saas:generate-recurring-invoices --days-ahead=5')
    ->dailyAt('00:10')
    ->withoutOverlapping();

// Ciclo de vida de suscripciones SaaS (respeta SAAS_ENFORCE_SUSPENSIONS=false por defecto)
Schedule::command('saas:process-subscriptions')
    ->dailyAt('00:15')
    ->withoutOverlapping();

// Marcado diario de facturas SaaS vencidas (pending -> overdue)
Schedule::command('saas:mark-overdue-invoices')
    ->dailyAt('00:20')
    ->withoutOverlapping();

// Cierre mensual de comisiones de vendedores SaaS (día 5 de cada mes)
Schedule::command('saas:close-seller-commissions')
    ->monthlyOn(5, '00:30')
    ->withoutOverlapping();

// Consolidación diaria de últimos catálogos de proveedores hacia tovaerp_master (red de seguridad)
Schedule::command('master:sync-supplier-catalogs --days=30')
    ->dailyAt('03:15')
    ->withoutOverlapping()
    ->runInBackground();

// Limpieza diaria de PDFs/imágenes temporales de facturas IA abandonados (>24h)
$scheduleTenantAware('invoices:clean-temp-documents --hours=24', function ($event) {
    $event->dailyAt('03:45')
        ->withoutOverlapping()
        ->runInBackground();
});

