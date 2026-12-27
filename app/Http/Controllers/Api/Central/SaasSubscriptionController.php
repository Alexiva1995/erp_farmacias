<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasSubscriptionServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\SendFounderPlanEmailRequest;
use App\Http\Requests\Central\StoreSaasPaymentRequest;
use App\Http\Requests\Central\StoreSaasPlanRequest;
use App\Http\Requests\Central\UpdateSaasPaymentRequest;
use App\Http\Requests\Central\UpdateSaasSubscriptionRequest;
use App\Http\Requests\Central\VerifyLicenseRequest;
use App\Http\Resources\Central\SaasPlanResource;
use App\Http\Resources\Central\SaasSubscriptionPaymentResource;
use App\Http\Resources\Central\SaasSubscriptionResource;
use App\Services\Tenancy\SaasSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaasSubscriptionController extends Controller
{
    public function __construct(
        protected SaasSubscriptionServiceInterface $subscriptionService,
        protected ?SaasSettingsService $settingsService = null
    ) {
        $this->settingsService ??= app(SaasSettingsService::class);
    }

    /**
     * Obtener métricas financieras y operativas de suscripciones (MRR, ARR, vencimientos).
     */
    public function metrics(Request $request): JsonResponse
    {
        $filters = [
            'seller_id' => $request->input('seller_id'),
            'from' => $request->input('from'),
            'to' => $request->input('to'),
        ];

        return response()->json([
            'data' => $this->subscriptionService->getDashboardMetrics($filters),
        ]);
    }

    /**
     * Obtener catálogo de planes SaaS.
     */
    public function plans(Request $request): JsonResponse
    {
        $onlyActive = $request->boolean('only_active', false);
        $plans = $this->subscriptionService->getPlans($onlyActive);

        return response()->json([
            'data' => SaasPlanResource::collection($plans),
        ]);
    }

    /**
     * Crear un nuevo plan SaaS.
     */
    public function storePlan(StoreSaasPlanRequest $request): JsonResponse
    {
        $plan = $this->subscriptionService->savePlan($request->validated());

        return response()->json([
            'message' => 'Plan de suscripción creado exitosamente.',
            'data' => new SaasPlanResource($plan),
        ], 201);
    }

    /**
     * Actualizar un plan SaaS existente.
     */
    public function updatePlan(StoreSaasPlanRequest $request, int $id): JsonResponse
    {
        $plan = $this->subscriptionService->savePlan($request->validated(), $id);

        return response()->json([
            'message' => 'Plan de suscripción actualizado exitosamente.',
            'data' => new SaasPlanResource($plan),
        ]);
    }

    /**
     * Eliminar un plan SaaS.
     */
    public function destroyPlan(int $id): JsonResponse
    {
        $this->subscriptionService->deletePlan($id);

        return response()->json([
            'message' => 'Plan eliminado exitosamente.',
        ]);
    }

    /**
     * Obtener listado paginado de pagos y renovaciones.
     */
    public function payments(Request $request): JsonResponse
    {
        $filters = [
            'tenant_id' => $request->input('tenant_id'),
            'seller_id' => $request->input('seller_id'),
            'status' => $request->input('status'),
            'search' => $request->input('search'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->subscriptionService->getPaginatedPayments($filters, $perPage);

        return SaasSubscriptionPaymentResource::collection($paginator)->response();
    }

    /**
     * Registrar un pago de licencia y renovar automáticamente el periodo.
     */
    public function storePayment(StoreSaasPaymentRequest $request): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $payment = $this->subscriptionService->registerPaymentAndRenew($request->validated(), $userId);

            return response()->json([
                'message' => 'Pago registrado y suscripción renovada exitosamente.',
                'data' => new SaasSubscriptionPaymentResource($payment),
            ], 201);
        } catch (\DomainException | \InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Sirve de forma autenticada y autorizada el comprobante de un pago SaaS.
     */
    public function paymentProof(Request $request, int $id)
    {
        $payment = \App\Models\SaasSubscriptionPayment::with('subscription:id,tenant_id,seller_id')->find($id);
        if (!$payment) {
            return response()->json(['message' => 'Pago SaaS no encontrado.'], 404);
        }

        $user = $request->user();
        if (!$user || !\Illuminate\Support\Facades\Gate::forUser($user)->allows('viewPaymentProof', [\App\Models\SaasSubscription::class, $payment])) {
            return response()->json(['message' => 'No autorizado para acceder a este comprobante.'], 403);
        }

        $relativePath = ltrim(str_replace('\\', '/', (string) ($payment->proof_path ?? '')), '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return response()->json(['message' => 'El pago no tiene un comprobante válido asociado.'], 404);
        }

        $disk = null;
        if (\Illuminate\Support\Facades\Storage::disk('local')->exists($relativePath)) {
            $disk = 'local';
        } elseif (\Illuminate\Support\Facades\Storage::disk('public')->exists($relativePath)) {
            $disk = 'public';
        }

        if ($disk === null) {
            return response()->json(['message' => 'Archivo de comprobante no encontrado.'], 404);
        }

        $fullPath = \Illuminate\Support\Facades\Storage::disk($disk)->path($relativePath);
        $filename = basename($relativePath);
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ];

        if ($request->boolean('download')) {
            return response()->download($fullPath, $filename, $headers);
        }

        return response()->file($fullPath, $headers);
    }

    /**
     * Aprobar un pago reportado por un cliente y renovar su licencia.
     */
    public function approvePayment(Request $request, int $paymentId): JsonResponse
    {
        $userId = $request->user()?->id ? (int) $request->user()->id : null;
        $payment = $this->subscriptionService->approvePayment($paymentId, $userId);

        return response()->json([
            'message' => 'Pago aprobado y licencia renovada exitosamente.',
            'data' => new SaasSubscriptionPaymentResource($payment),
        ]);
    }

    /**
     * Rechazar un pago reportado.
     */
    public function rejectPayment(Request $request, int $paymentId): JsonResponse
    {
        $notes = $request->input('notes') ? (string) $request->input('notes') : null;
        $payment = $this->subscriptionService->rejectPayment($paymentId, $notes);

        return response()->json([
            'message' => 'Pago rechazado.',
            'data' => new SaasSubscriptionPaymentResource($payment),
        ]);
    }

    /**
     * Actualizar un pago SaaS existente y sincronizar la fecha de vencimiento si aplica.
     */
    public function updatePayment(UpdateSaasPaymentRequest $request, int $paymentId): JsonResponse
    {
        $payment = $this->subscriptionService->updatePayment($paymentId, $request->validated());

        return response()->json([
            'message' => 'Pago actualizado exitosamente.',
            'data' => new SaasSubscriptionPaymentResource($payment),
        ]);
    }

    /**
     * Eliminar o anular un pago SaaS y revertir el vencimiento si correspondía al último pago.
     */
    public function destroyPayment(int $paymentId): JsonResponse
    {
        $this->subscriptionService->deletePayment($paymentId);

        return response()->json([
            'message' => 'Pago eliminado y suscripción actualizada exitosamente.',
        ]);
    }

    /**
     * Obtener detalle de la suscripción/licencia de un tenant.
     */
    public function showSubscription(string $tenantId): JsonResponse
    {
        $tenant = \App\Models\Tenant::find($tenantId);
        if (!$tenant) {
            return response()->json(['message' => "Tenant '{$tenantId}' no encontrado."], 404);
        }

        $subscription = $this->subscriptionService->syncTenantSubscription($tenant);
        $subscription->load(['plan', 'tenant:id,is_master,is_demo,exclude_from_inventory_count,seller_id,can_create_branches,logo_path,created_at', 'tenant.domains:id,domain,tenant_id', 'seller:id,code,name']);

        return response()->json([
            'data' => new SaasSubscriptionResource($subscription),
        ]);
    }

    /**
     * Actualizar vigencia, límites, overrides de módulos y vendedor de una licencia SaaS.
     */
    public function updateSubscription(UpdateSaasSubscriptionRequest $request, string $tenantId): JsonResponse
    {
        try {
            $subscription = $this->subscriptionService->updateSubscription($tenantId, $request->validated());

            return response()->json([
                'message' => 'Licencia actualizada exitosamente.',
                'data' => new SaasSubscriptionResource($subscription),
            ]);
        } catch (\DomainException | \InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Cambiar estado operativo de la licencia de un tenant (activar, suspender, etc.).
     */
    public function toggleStatus(Request $request, string $tenantId): JsonResponse
    {
        try {
            $status = (string) $request->input('status', 'active');
            $subscription = $this->subscriptionService->changeSubscriptionStatus($tenantId, $status);

            return response()->json([
                'message' => 'Estado de la licencia actualizado exitosamente.',
                'data' => new SaasSubscriptionResource($subscription),
            ]);
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Regenerar la llave de licencia de un tenant.
     */
    public function regenerateKey(string $tenantId): JsonResponse
    {
        $subscription = $this->subscriptionService->regenerateLicenseKey($tenantId);

        return response()->json([
            'message' => 'Llave de licencia regenerada exitosamente.',
            'data' => new SaasSubscriptionResource($subscription),
        ]);
    }

    /**
     * Ejecutar corte y verificación manual de vencimientos.
     */
    public function processExpirations(): JsonResponse
    {
        $result = $this->subscriptionService->processExpirationsAndSuspensions();
        $enforced = (bool) ($result['enforced'] ?? false);
        $movedToGrace = (int) ($result['moved_to_grace'] ?? 0);

        $message = $enforced
            ? "Corte procesado: {$movedToGrace} en gracia, {$result['moved_to_past_due']} vencidas, {$result['moved_to_suspended']} suspendidas."
            : 'Modo sin bloqueo activo (SAAS_ENFORCE_SUSPENSIONS=false). No se aplicaron suspensiones automáticas.';

        return response()->json([
            'message' => $message,
            'data' => $result,
        ]);
    }

    /**
     * Endpoint público para verificar la validez de una llave de licencia (clientes remotos / híbridos).
     */
    public function verifyLicense(VerifyLicenseRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->subscriptionService->verifyLicenseKey(
            (string) $validated['license_key'],
            $validated['domain'] ?? null,
            $validated['tenant_id'] ?? null
        );

        return response()->json([
            'data' => $result,
        ], $result['valid'] ? 200 : 422);
    }

    /**
     * Obtener el estado de suscripción actual del tenant autenticado (Portal del Cliente).
     */
    public function mySubscription(Request $request): JsonResponse
    {
        $tenantId = (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant)
            ? (string) tenancy()->tenant->id
            : (string) $request->input('tenant_id', '');

        if (empty($tenantId)) {
            return response()->json(['data' => null]);
        }

        $tenant = \App\Models\Tenant::find($tenantId);
        if (!$tenant) {
            return response()->json(['data' => null]);
        }

        $subscription = $this->subscriptionService->syncTenantSubscription($tenant);
        $subscription->load(['plan', 'payments' => fn ($q) => $q->orderBy('created_at', 'desc')->limit(10)]);

        return response()->json([
            'data' => new SaasSubscriptionResource($subscription),
        ]);
    }

    /**
     * Reportar un pago de mensualidad o upgrade desde el portal del tenant.
     */
    public function reportMyPayment(StoreSaasPaymentRequest $request): JsonResponse
    {
        $data = $request->validated();
        $tenantId = (function_exists('tenancy') && tenancy()->initialized && tenancy()->tenant)
            ? (string) tenancy()->tenant->id
            : (string) ($data['tenant_id'] ?? '');

        $data['tenant_id'] = $tenantId;
        $data['auto_approve'] = false;
        $data['reported_by'] = $request->user()?->username ?? $request->user()?->email ?? 'Cliente Tenant';

        $payment = $this->subscriptionService->registerPaymentAndRenew($data);

        return response()->json([
            'message' => 'Pago reportado exitosamente. Será verificado por administración para extender su licencia.',
            'data' => new SaasSubscriptionPaymentResource($payment),
        ], 201);
    }

    /**
     * Enviar correo de cobro de mensualidad al tenant usando su plan, precio y fecha de vencimiento.
     */
    public function sendBillingEmail(Request $request, string $tenantId): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['nullable', 'email', 'max:150'],
            'rate' => ['nullable', 'numeric', 'min:1'],
        ]);

        $tenant = \App\Models\Tenant::with('domains')->findOrFail($tenantId);
        $subscription = $this->subscriptionService->syncTenantSubscription($tenant);

        $recipient = !empty($validated['email']) ? (string) $validated['email'] : (string) ($subscription->contact_email ?? '');
        if (empty($recipient)) {
            return response()->json([
                'message' => 'El tenant no tiene un correo de contacto configurado. Ingresa un correo para enviar el cobro.',
            ], 422);
        }

        // Persistir el correo en la suscripción del tenant si fue ingresado o actualizado
        if (!empty($validated['email']) && $validated['email'] !== $subscription->contact_email) {
            $subscription->update(['contact_email' => $recipient]);
        }

        $rate = (float) ($validated['rate'] ?? $this->settingsService->defaultCopRate());
        $data = $this->buildBillingData($tenant, $subscription, $rate);

        try {
            $this->configureDynamicMailer();
            \Illuminate\Support\Facades\Mail::to($recipient)->send(new \App\Mail\CobroMensualidadMail($data));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Error enviando correo de cobro al tenant {$tenantId} ({$recipient}): " . $e->getMessage());

            return response()->json([
                'message' => 'No se pudo enviar el correo de cobro: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => "Correo de cobro enviado exitosamente a {$recipient}.",
        ]);
    }

    /**
     * Enviar correo comercial del Plan Fundador (beneficios Plan Pro a tarifa Plan Basic) al tenant.
     */
    public function sendFounderPlanEmail(SendFounderPlanEmailRequest $request, string $tenantId): JsonResponse
    {
        $validated = $request->validated();

        $tenant = \App\Models\Tenant::with('domains')->findOrFail($tenantId);
        $subscription = $this->subscriptionService->syncTenantSubscription($tenant);

        $recipient = !empty($validated['email']) ? (string) $validated['email'] : (string) ($subscription->contact_email ?? '');
        if (empty($recipient)) {
            return response()->json([
                'message' => 'El tenant no tiene un correo de contacto configurado. Ingresa un correo para enviar la propuesta del Plan Fundador.',
            ], 422);
        }

        // Persistir el correo en la suscripción del tenant si fue ingresado o actualizado
        if (!empty($validated['email']) && $validated['email'] !== $subscription->contact_email) {
            $subscription->update(['contact_email' => $recipient]);
        }

        $domain = $tenant->domains->first()?->domain ?? "{$tenant->id}.tovaerp.com";
        $data = [
            'company_name' => $subscription->company_name ?: ($tenant->company_name ?: $tenant->id),
            'site_name' => $domain,
            'site_url' => "https://{$domain}/",
        ];

        try {
            $this->configureDynamicMailer();
            \Illuminate\Support\Facades\Mail::to($recipient)->send(new \App\Mail\FounderPlanMail($data));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Error enviando correo Plan Fundador al tenant {$tenantId} ({$recipient}): " . $e->getMessage());

            return response()->json([
                'message' => 'No se pudo enviar el correo del Plan Fundador: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => "Correo Plan Fundador enviado exitosamente a {$recipient}.",
        ]);
    }

    /**
     * Webhook público (firmado) para que el tenant informe que pagará su mensualidad en efectivo.
     */
    public function reportCashPayment(Request $request, string $tenantId)
    {
        if (!$request->hasValidSignature()) {
            return response('Enlace inválido o expirado.', 403);
        }

        $tenant = \App\Models\Tenant::with('domains')->findOrFail($tenantId);
        $subscription = $this->subscriptionService->syncTenantSubscription($tenant);
        $domain = $tenant->domains->first()?->domain ?? "{$tenant->id}.tovaerp.com";
        $usdAmount = (float) ($tenant->monthly_price > 0
            ? $tenant->monthly_price
            : ($subscription->price_agreed_usd ?: ($subscription->plan?->price_usd ?: 30.0)));
        $planName = $subscription->plan?->name ?? strtoupper((string) ($subscription->plan_code ?: 'basic'));

        try {
            $this->configureDynamicMailer();
            $adminEmail = trim((string) (\App\Models\GeneralSetting::first()?->gmail_sync_email ?? ''));
            $configNotifyEmail = trim((string) ($this->settingsService->billing()['admin_notify_email'] ?? ''));
            $notifyTo = $adminEmail !== '' ? $adminEmail : $configNotifyEmail;
            if ($notifyTo === '') {
                return response('No hay correo administrativo configurado para notificaciones de pago.', 422);
            }

            $body = "El cliente del sitio {$domain} (Tenant: {$tenant->id}) ha informado que realizará el pago de su mensualidad en EFECTIVO.\n\n"
                . "Plan: {$planName}\n"
                . "Monto: " . number_format($usdAmount, 2, '.', ',') . " USD\n"
                . "Correo de contacto: " . ($subscription->contact_email ?: 'No registrado') . "\n"
                . "Fecha de solicitud: " . now()->format('d/m/Y H:i');

            \Illuminate\Support\Facades\Mail::raw($body, function ($message) use ($notifyTo, $domain) {
                $message->to($notifyTo)
                    ->subject("💵 Solicitud de Pago en Efectivo — {$domain}");
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("Error notificando pago en efectivo para {$tenantId}: " . $e->getMessage());
            return response('No se pudo procesar la notificación en este momento. Intenta más tarde.', 500);
        }

        return response(
            '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><title>Pago en Efectivo Informado</title></head>'
            . '<body style="font-family:sans-serif;background:#f0f2f5;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;">'
            . '<div style="background:#fff;padding:32px;border-radius:14px;max-width:460px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,0.08);">'
            . '<h2 style="color:#7A0099;margin-top:0;">¡Solicitud Recibida!</h2>'
            . '<p style="color:#4b5563;line-height:1.5;">Hemos notificado a administración tu solicitud de pago en <strong>efectivo</strong> para <strong>' . e($domain) . '</strong>.</p>'
            . '</div></body></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8']
        );
    }

    /**
     * Construye los datos del correo de cobro, incluyendo la tasa más alta entre EUR y BINANCE para Bs.
     */
    public function buildBillingData(\App\Models\Tenant $tenant, \App\Models\SaasSubscription $subscription, float $rate = 3400): array
    {
        $subscription->loadMissing('plan');
        $planCode = strtolower((string) ($subscription->plan_code ?: $tenant->plan ?: 'basic'));
        $planPriceUsd = (float) ($subscription->plan?->price_usd
            ?? \App\Models\SaasPlan::where('code', $planCode)->value('price_usd')
            ?? ($planCode === 'pro' ? 50.0 : ($planCode === 'enterprise' ? 499.0 : 30.0)));
        $usdAmount = (float) ($tenant->monthly_price > 0
            ? $tenant->monthly_price
            : ($subscription->price_agreed_usd ?: ($planPriceUsd ?: 30.0)));
        $discountUsd = $planPriceUsd > $usdAmount ? round($planPriceUsd - $usdAmount, 2) : 0.0;
        $planName = $subscription->plan?->name ?? strtoupper((string) ($subscription->plan_code ?: 'basic'));
        $domain = $tenant->domains->first()?->domain ?? "{$tenant->id}.tovaerp.com";

        $dueDate = $subscription->current_period_ends_at
            ? \Carbon\Carbon::parse($subscription->current_period_ends_at)
            : \Carbon\Carbon::today()->addMonth();

        $periodStart = (clone $dueDate)->subMonth()->format('d/m/Y');
        $periodEnd = $dueDate->format('d/m/Y');

        // Obtener la tasa más alta entre EUR y BINANCE
        $eurRate = (float) (\App\Models\ExchangeRate::where('currency_code', 'EUR')->orderByDesc('id')->value('rate') ?? 0);
        $binanceRate = (float) (\App\Models\ExchangeRate::where('currency_code', 'BINANCE')->orderByDesc('id')->value('rate') ?? 0);
        $bsRate = max($eurRate, $binanceRate);
        $bsRateSource = $binanceRate >= $eurRate && $binanceRate > 0 ? 'Binance' : 'EUR';

        $billing = $this->settingsService->billing();

        return [
            'site_url' => "https://{$domain}/",
            'site_name' => $domain,
            'plan_name' => $planName,
            'plan_price_usd' => $planPriceUsd,
            'discount_usd' => $discountUsd,
            'discount_cop' => $discountUsd * $rate,
            'period' => "{$periodStart} al {$periodEnd}",
            'usd_amount' => $usdAmount,
            'rate' => $rate,
            'cop_amount' => $usdAmount * $rate,
            'bs_rate' => $bsRate,
            'bs_rate_source' => $bsRateSource,
            'bs_amount' => $usdAmount * $bsRate,
            'bs_banco' => (string) ($billing['bs_banco'] ?? ''),
            'bs_cuenta' => (string) ($billing['bs_cuenta'] ?? ''),
            'bs_titular' => (string) ($billing['bs_titular'] ?? ''),
            'bs_cedula' => (string) ($billing['bs_cedula'] ?? ''),
            'banco_cuenta' => (string) ($billing['cop_cuenta'] ?? ''),
            'banco_titular' => (string) ($billing['cop_titular'] ?? ''),
            'banco_cc' => (string) ($billing['cop_cc'] ?? ''),
            'binance_email' => (string) ($billing['binance_email'] ?? ''),
            'cash_report_url' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'saas.report-cash-payment',
                now()->addDays(30),
                ['tenantId' => $tenant->id]
            ),
        ];
    }

    /**
     * Configura dinámicamente el mailer SMTP usando las credenciales Gmail de GeneralSetting si existen.
     */
    public function configureDynamicMailer(): void
    {
        $settings = \App\Models\GeneralSetting::first();
        $syncEmail = trim((string) ($settings?->gmail_sync_email ?? ''));
        $rawSyncPass = (string) ($settings?->gmail_sync_password ?? '');

        if ($syncEmail !== '' && $rawSyncPass !== '') {
            try {
                $syncPass = \App\Helpers\FtpCrypt::decrypt($rawSyncPass);
            } catch (\Throwable) {
                $syncPass = $rawSyncPass;
            }

            config([
                'mail.default' => 'smtp',
                'mail.mailers.smtp.host' => 'smtp.gmail.com',
                'mail.mailers.smtp.port' => 465,
                'mail.mailers.smtp.encryption' => 'ssl',
                'mail.mailers.smtp.username' => $syncEmail,
                'mail.mailers.smtp.password' => $syncPass,
                'mail.mailers.smtp.verify_peer' => false,
                'mail.from.address' => $syncEmail,
                'mail.from.name' => $settings?->app_name ?: config('mail.from.name', 'TOVA ERP'),
            ]);

            \Illuminate\Support\Facades\Mail::purge('smtp');
        }
    }
}
