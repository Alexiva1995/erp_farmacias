<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SaasBillingCycleEnum;
use App\Enums\SaasSubscriptionStatusEnum;
use App\Http\Controllers\Api\Central\SaasSubscriptionController;
use App\Mail\CobroMensualidadMail;
use App\Models\SaasSubscription;
use App\Services\Tenancy\SaasSettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

class SendOverdueBillingEmailsCommand extends Command
{
    /**
     * Nombre y firma del comando Artisan.
     */
    protected $signature = 'saas:send-overdue-billing-emails {--dry-run : Simula el envío sin despachar correos reales}';

    /**
     * Descripción del comando.
     */
    protected $description = 'Envía diariamente el correo de cobro a los tenants clientes cuya suscripción se encuentra vencida.';

    public function handle(SaasSubscriptionController $controller, SaasSettingsService $settingsService): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $query = SaasSubscription::query()
            ->with(['tenant.domains', 'plan'])
            ->whereNotNull('contact_email')
            ->where('contact_email', '!=', '')
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '<', now()->startOfDay())
            ->where('billing_cycle', '!=', SaasBillingCycleEnum::LIFETIME->value)
            ->where('status', '!=', SaasSubscriptionStatusEnum::CANCELLED->value);

        // Excluir explícitamente al Tenant Maestro y entornos demo (nunca reciben correos de mora)
        if (Schema::hasTable('tenants')) {
            $hasMasterCol = Schema::hasColumn('tenants', 'is_master');
            $hasDemoCol = Schema::hasColumn('tenants', 'is_demo');
            if ($hasMasterCol || $hasDemoCol) {
                $query->whereHas('tenant', static function ($q) use ($hasMasterCol, $hasDemoCol): void {
                    if ($hasMasterCol) {
                        $q->where('is_master', false);
                    }
                    if ($hasDemoCol) {
                        $q->where(static function ($demoQuery): void {
                            $demoQuery->where('is_demo', false)->orWhereNull('is_demo');
                        });
                    }
                });
            }
        }

        $overdueSubscriptions = $query->get();

        if ($overdueSubscriptions->isEmpty()) {
            $this->info('No hay suscripciones vencidas con correo de contacto.');
            return self::SUCCESS;
        }

        if (!$dryRun) {
            $controller->configureDynamicMailer();
        }

        $defaultCopRate = $settingsService->defaultCopRate();
        $sent = 0;

        foreach ($overdueSubscriptions as $subscription) {
            $tenant = $subscription->tenant;
            if (!$tenant || $tenant->isMaster() || $tenant->isDemo()) {
                continue;
            }

            if ($dryRun) {
                $this->line("[DRY-RUN] Correo pendiente para tenant {$tenant->id} ({$subscription->contact_email}).");
                $sent++;
                continue;
            }

            try {
                $data = $controller->buildBillingData($tenant, $subscription, $defaultCopRate);
                Mail::to($subscription->contact_email)->send(new CobroMensualidadMail($data));
                $sent++;
            } catch (\Throwable $e) {
                Log::error("Error en envío diario de cobro vencido para tenant {$tenant->id}: " . $e->getMessage());
            }
        }

        $this->info($dryRun
            ? "Simulación completada. Correos elegibles: {$sent}."
            : "Correos de cobro vencido enviados: {$sent}.");

        return self::SUCCESS;
    }
}
