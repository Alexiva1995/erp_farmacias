<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasSubscription;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantSubscriptionIsActive
{
    /**
     * Verifica que la licencia del tenant activo no esté suspendida al intentar ejecutar operaciones de escritura.
     *
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Bloqueo duro deshabilitado por defecto mediante config('saas.enforce_suspensions', false).
        if (!config('saas.enforce_suspensions', false)) {
            return $next($request);
        }

        // Solo aplica en contexto tenant inicializado y nunca bloquea al Tenant Maestro.
        if (!function_exists('tenancy') || !tenancy()->initialized || !tenancy()->tenant) {
            return $next($request);
        }

        $tenant = tenancy()->tenant;
        if ($tenant->isMaster()) {
            return $next($request);
        }

        // Permitir lectura y el portal de suscripción para que el cliente pueda reportar su pago.
        if (
            in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            || $request->is('api/my-subscription*')
            || $request->is('api/public/*')
            || $request->is('api/logout')
        ) {
            return $next($request);
        }

        $tenantId = (string) $tenant->id;
        $status = Cache::remember("saas_subscription_state:{$tenantId}", now()->addMinutes(5), static function () use ($tenantId): ?string {
            try {
                $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));
                if (!Schema::connection($centralConn)->hasTable('saas_subscriptions')) {
                    return null;
                }

                return SaasSubscription::where('tenant_id', $tenantId)->value('status');
            } catch (\Throwable) {
                return null;
            }
        });

        $statusEnum = $status ? SaasSubscriptionStatusEnum::tryFrom($status) : null;
        if ($statusEnum && !$statusEnum->canOperate()) {
            return response()->json([
                'message' => 'Licencia suspendida o cancelada. Regularice su pago para continuar operando.',
                'subscription_status' => $statusEnum->value,
            ], 402);
        }

        return $next($request);
    }
}
