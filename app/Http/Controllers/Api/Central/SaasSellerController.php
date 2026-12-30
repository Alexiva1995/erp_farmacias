<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use App\Contracts\Tenancy\SaasSellerCommissionServiceInterface;
use App\Contracts\Tenancy\SaasSellerPayoutServiceInterface;
use App\Contracts\Tenancy\SaasSellerServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\AssignTenantSellerRequest;
use App\Http\Requests\Central\GeneratePendingCommissionsRequest;
use App\Http\Requests\Central\ReportSellerPaymentRequest;
use App\Http\Requests\Central\ResetSaasSellerPasswordRequest;
use App\Http\Requests\Central\StoreSaasSellerPayoutRequest;
use App\Http\Requests\Central\StoreSaasSellerRequest;
use App\Http\Requests\Central\StoreSellerRouteLogRequest;
use App\Http\Requests\Central\StoreSellerRouteVisitRequest;
use App\Http\Requests\Central\ValidateSellerRouteLogRequest;
use App\Models\SaasLead;
use App\Models\SaasSellerRouteVisit;
use App\Http\Requests\Central\UpdateSaasCompensationRulesRequest;
use App\Http\Requests\Central\UpdateSaasSellerRequest;
use App\Http\Resources\Central\SaasInvoiceResource;
use App\Http\Resources\Central\SaasSellerAssignmentResource;
use App\Http\Resources\Central\SaasSellerCommissionResource;
use App\Http\Resources\Central\SaasSellerPayoutResource;
use App\Http\Resources\Central\SaasSellerResource;
use App\Http\Resources\Central\SaasSellerRouteLogResource;
use App\Http\Resources\Central\SaasSubscriptionPaymentResource;
use App\Http\Resources\TenantResource;
use App\Models\SaasSeller;
use App\Models\SaasSellerRouteLog;
use App\Services\Tenancy\SaasCommercialCompensationService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

class SaasSellerController extends Controller
{
    public function __construct(
        protected SaasSellerServiceInterface $sellerService,
        protected SaasCommercialCompensationService $compensationService,
        protected SaasInvoiceServiceInterface $invoiceService,
        protected SaasSellerCommissionServiceInterface $commissionService,
        protected SaasSellerPayoutServiceInterface $payoutService
    ) {}

    /**
     * Resuelve y valida que el usuario autenticado tenga un perfil vendedor activo y habilitado.
     *
     * @return array{seller: SaasSeller|null, error: JsonResponse|null}
     */
    protected function resolveAuthenticatedSeller(Request $request): array
    {
        $user = $request->user();
        if (!$user) {
            return [
                'seller' => null,
                'error' => response()->json(['message' => 'No autenticado.'], 401),
            ];
        }

        $seller = $this->sellerService->findSellerByUserId((int) $user->id);
        if (!$seller) {
            return [
                'seller' => null,
                'error' => response()->json([
                    'message' => 'Tu usuario no está vinculado a un perfil de vendedor SaaS.',
                ], 403),
            ];
        }

        if (!(bool) $seller->is_active || !(bool) ($seller->access_enabled ?? false)) {
            return [
                'seller' => null,
                'error' => response()->json([
                    'message' => 'Tu acceso al Portal de Vendedores está deshabilitado o inactivo.',
                ], 403),
            ];
        }

        return ['seller' => $seller, 'error' => null];
    }

    /**
     * Verifica que un vendedor sin permisos globales solo consulte su propia cartera.
     */
    protected function authorizeSellerScope(Request $request, SaasSeller $seller): ?JsonResponse
    {
        if (Gate::forUser($request->user())->allows('viewAny', SaasSeller::class)) {
            return null;
        }

        if (Gate::forUser($request->user())->allows('view', $seller)) {
            return null;
        }

        return response()->json([
            'message' => 'Acceso denegado: solo puedes consultar tu propia cartera comercial.',
        ], 403);
    }

    /**
     * Listado paginado de vendedores SaaS con conteo de cartera asignada.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'search' => $request->input('search'),
            'is_active' => $request->input('is_active'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->sellerService->getPaginatedSellers($filters, $perPage);

        return SaasSellerResource::collection($paginator)->response();
    }

    /**
     * Perfil comercial, cartera resumida y estimación de comisiones del vendedor autenticado.
     */
    public function me(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $period = $request->input('period');
        $summary = $this->sellerService->getSellerCompensationSummary($seller->id, $period ? (string) $period : null);

        return response()->json([
            'data' => [
                'seller' => new SaasSellerResource($seller),
                'summary' => $summary,
            ],
        ]);
    }

    /**
     * Resumen de métricas de cartera y compensación real del vendedor autenticado.
     */
    public function meSummary(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $period = $request->input('period');
        $summary = $this->sellerService->getSellerCompensationSummary($seller->id, $period ? (string) $period : null);

        return response()->json([
            'data' => $summary,
        ]);
    }

    /**
     * Cartera paginada de clientes asignados al vendedor autenticado.
     */
    public function mePortfolio(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $perPage = max(1, min((int) $request->input('per_page', 25), 100));
        $paginator = $this->sellerService->getSellerPortfolio($seller->id, $perPage);

        return TenantResource::collection($paginator)->response();
    }

    /**
     * Facturas SaaS acotadas estrictamente al seller_id del vendedor autenticado.
     */
    public function meInvoices(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $filters = [
            'seller_id' => $seller->id,
            'status' => $request->input('status'),
            'due_from' => $request->input('due_from'),
            'due_to' => $request->input('due_to'),
            'search' => $request->input('search'),
        ];
        $perPage = max(1, min((int) $request->input('per_page', 25), 100));

        $paginator = $this->invoiceService->getPaginatedInvoices($filters, $perPage);

        return SaasInvoiceResource::collection($paginator)->response();
    }

    /**
     * Pagos SaaS acotados estrictamente al seller_id del vendedor autenticado.
     */
    public function mePayments(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $filters = [
            'seller_id' => $seller->id,
            'status' => $request->input('status'),
            'paid_from' => $request->input('paid_from'),
            'paid_to' => $request->input('paid_to'),
            'search' => $request->input('search'),
        ];
        $perPage = max(1, min((int) $request->input('per_page', 25), 100));

        $paginator = $this->invoiceService->getPaginatedPayments($filters, $perPage);

        return SaasSubscriptionPaymentResource::collection($paginator)->response();
    }

    /**
     * Listado paginado de jornadas de ruta del vendedor autenticado.
     */
    public function meRouteLogs(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $query = SaasSellerRouteLog::query()
            ->select(['id', 'seller_id', 'route_date', 'visits_count', 'zone', 'notes', 'status', 'validated_by', 'validated_at', 'created_at'])
            ->with(['visits:id,route_log_id,lead_id,pharmacy_name,visited_at,photo_path,notes,created_at', 'validator:id,username'])
            ->where('seller_id', $seller->id);

        if ($request->filled('period')) {
            try {
                $refDate = \Carbon\Carbon::createFromFormat('Y-m', (string) $request->input('period'));
                $query->whereBetween('route_date', [
                    $refDate->copy()->startOfMonth()->toDateString(),
                    $refDate->copy()->endOfMonth()->toDateString(),
                ]);
            } catch (\Throwable) {
                // Ignorar período con formato inválido
            }
        }

        $perPage = max(1, min((int) $request->input('per_page', 31), 100));
        $paginator = $query->orderBy('route_date', 'desc')->paginate($perPage);

        return SaasSellerRouteLogResource::collection($paginator)->response();
    }

    /**
     * Registrar o actualizar jornada diaria de ruta del vendedor autenticado (siempre pending).
     */
    public function storeMeRouteLog(StoreSellerRouteLogRequest $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validated();
        $routeDate = (string) $validated['route_date'];

        $existing = SaasSellerRouteLog::query()
            ->where('seller_id', $seller->id)
            ->whereDate('route_date', $routeDate)
            ->first();

        if ($existing && (string) $existing->status === 'validated') {
            return response()->json([
                'message' => 'Esta jornada ya fue validada y no puede modificarse.',
            ], 422);
        }

        $log = SaasSellerRouteLog::query()->updateOrCreate(
            [
                'seller_id' => $seller->id,
                'route_date' => $routeDate,
            ],
            [
                'visits_count' => (int) $validated['visits_count'],
                'zone' => $validated['zone'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'status' => 'pending',
                'validated_by' => null,
                'validated_at' => null,
            ]
        );

        return response()->json([
            'message' => 'Jornada de ruta registrada correctamente para validación.',
            'data' => new SaasSellerRouteLogResource($log->load('visits')),
        ], $existing ? 200 : 201);
    }

    /**
     * Registrar una visita individual con evidencia fotográfica (nombre, hora, foto) y lead opcional.
     */
    public function storeMeRouteVisit(StoreSellerRouteVisitRequest $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validated();
        $routeDate = (string) $validated['route_date'];

        $log = SaasSellerRouteLog::query()->firstOrCreate(
            [
                'seller_id' => $seller->id,
                'route_date' => $routeDate,
            ],
            [
                'visits_count' => 0,
                'zone' => $validated['zone'] ?? null,
                'status' => 'pending',
            ]
        );

        if ((string) $log->status === 'validated') {
            return response()->json([
                'message' => 'Esta jornada ya fue validada y no acepta más visitas.',
            ], 422);
        }

        if (!empty($validated['zone']) && empty($log->zone)) {
            $log->zone = (string) $validated['zone'];
            $log->save();
        }

        $photoPath = $request->file('photo')->store('saas/route-visits', 'public');
        $leadId = null;

        // Opcionalmente crea el prospecto en saas_leads para evitar doble captura
        if (!empty($validated['create_lead'])) {
            $phone = !empty($validated['phone']) ? trim((string) $validated['phone']) : null;
            $phoneNormalized = $phone ? preg_replace('/\D+/', '', $phone) : null;

            $lead = SaasLead::query()->create([
                'pharmacy_name' => trim((string) $validated['pharmacy_name']),
                'owner_name' => !empty($validated['owner_name']) ? trim((string) $validated['owner_name']) : null,
                'phone' => $phone,
                'phone_normalized' => $phoneNormalized !== '' ? $phoneNormalized : null,
                'channel' => 'visit',
                'status' => 'contactado',
                'last_contact_at' => now(),
                'seller_id' => $seller->id,
                'notes' => !empty($validated['notes']) ? trim((string) $validated['notes']) : 'Registrado desde visita de ruta.',
                'source' => 'route_visit',
            ]);
            $leadId = $lead->id;
        }

        $visit = SaasSellerRouteVisit::query()->create([
            'route_log_id' => $log->id,
            'lead_id' => $leadId,
            'pharmacy_name' => trim((string) $validated['pharmacy_name']),
            'visited_at' => !empty($validated['visited_at']) ? trim((string) $validated['visited_at']) : now()->format('H:i'),
            'photo_path' => $photoPath,
            'notes' => !empty($validated['notes']) ? trim((string) $validated['notes']) : null,
        ]);

        // Recalcular automáticamente el conteo de visitas según evidencia real subida
        $log->visits_count = max((int) $log->visits_count, $log->visits()->count());
        $log->status = 'pending';
        $log->save();

        return response()->json([
            'message' => 'Visita con evidencia registrada correctamente.',
            'data' => new SaasSellerRouteLogResource($log->refresh()->load(['visits', 'validator:id,username'])),
            'visit_id' => $visit->id,
        ], 201);
    }

    /**
     * Eliminar una visita de evidencia perteneciente al vendedor autenticado si la jornada sigue pendiente.
     */
    public function destroyMeRouteVisit(Request $request, int $visitId): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $visit = SaasSellerRouteVisit::query()->with('routeLog')->findOrFail($visitId);
        $log = $visit->routeLog;

        if (!$log || (int) $log->seller_id !== (int) $seller->id) {
            return response()->json(['message' => 'No autorizado para eliminar esta visita.'], 403);
        }

        if ((string) $log->status === 'validated') {
            return response()->json(['message' => 'No puedes eliminar visitas de una jornada ya validada.'], 422);
        }

        if ($visit->photo_path) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($visit->photo_path);
        }

        $visit->delete();
        $log->visits_count = $log->visits()->count();
        $log->save();

        return response()->json([
            'message' => 'Visita eliminada.',
            'data' => new SaasSellerRouteLogResource($log->refresh()->load(['visits', 'validator:id,username'])),
        ]);
    }

    /**
     * Listado administrativo de jornadas de ruta con evidencias fotográficas para validación de viáticos.
     */
    public function adminRouteLogs(Request $request): JsonResponse
    {
        $query = SaasSellerRouteLog::query()
            ->select(['id', 'seller_id', 'route_date', 'visits_count', 'zone', 'notes', 'status', 'validated_by', 'validated_at', 'created_at'])
            ->with([
                'seller:id,name,code',
                'validator:id,username',
                'visits:id,route_log_id,lead_id,pharmacy_name,visited_at,photo_path,notes,created_at',
            ]);

        if ($request->filled('seller_id') && $request->input('seller_id') !== 'all') {
            $query->where('seller_id', (int) $request->input('seller_id'));
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }

        if ($request->filled('period')) {
            try {
                $refDate = \Carbon\Carbon::createFromFormat('Y-m', (string) $request->input('period'));
                $query->whereBetween('route_date', [
                    $refDate->copy()->startOfMonth()->toDateString(),
                    $refDate->copy()->endOfMonth()->toDateString(),
                ]);
            } catch (\Throwable) {
                // Ignorar período inválido
            }
        }

        $paginator = $query->orderBy('route_date', 'desc')->orderBy('id', 'desc')->paginate(30);

        return SaasSellerRouteLogResource::collection($paginator)->response();
    }

    /**
     * Aprobar o rechazar una jornada de ruta para liquidación de viático (solo admin).
     */
    public function validateRouteLog(ValidateSellerRouteLogRequest $request, int $id): JsonResponse
    {
        $log = SaasSellerRouteLog::query()->findOrFail($id);
        $validated = $request->validated();
        $status = (string) $validated['status'];

        $log->status = $status;
        if (array_key_exists('notes', $validated)) {
            $log->notes = $validated['notes'];
        }

        if ($status === 'validated') {
            $log->validated_by = (int) $request->user()->id;
            $log->validated_at = now();
        } else {
            $log->validated_by = null;
            $log->validated_at = null;
        }

        $log->save();

        return response()->json([
            'message' => $status === 'validated'
                ? 'Jornada validada para viático.'
                : ($status === 'rejected' ? 'Jornada rechazada.' : 'Jornada marcada como pendiente.'),
            'data' => new SaasSellerRouteLogResource($log->refresh()->load(['seller:id,name,code', 'validator:id,username', 'visits'])),
        ]);
    }

    /**
     * Reportar pago en estado pending únicamente sobre facturas de la cartera del vendedor autenticado.
     */
    public function meReportPayment(ReportSellerPaymentRequest $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $validated = $request->validated();
        $invoiceId = (int) $validated['saas_invoice_id'];

        try {
            $invoice = $this->invoiceService->getInvoiceById($invoiceId);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }

        if ((int) ($invoice->seller_id ?? 0) !== (int) $seller->id) {
            return response()->json([
                'message' => 'Acceso denegado: la factura seleccionada no pertenece a tu cartera comercial.',
            ], 403);
        }

        try {
            $payload = array_merge($validated, [
                'auto_approve' => false,
                'renew_subscription' => false,
                'reported_by' => $seller->name . ' (Asesor)',
            ]);

            $payment = $this->invoiceService->registerInvoicePayment(
                $invoiceId,
                $payload,
                $request->file('proof'),
                null
            );

            return response()->json([
                'message' => 'Pago reportado exitosamente. Quedó pendiente de aprobación administrativa.',
                'data' => new SaasSubscriptionPaymentResource($payment),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Lista ligera de usuarios disponibles en contexto Maestro para vincular como vendedores.
     */
    public function availableUsers(Request $request): JsonResponse
    {
        $includeUserId = $request->filled('include_user_id') ? (int) $request->input('include_user_id') : null;

        return response()->json([
            'data' => $this->sellerService->getAvailableAccessUsers($includeUserId),
        ]);
    }

    /**
     * Obtiene las reglas globales de compensación comercial vigentes.
     */
    public function getGlobalCompensationRules(): JsonResponse
    {
        return response()->json([
            'data' => $this->compensationService->getGlobalRules(),
        ]);
    }

    /**
     * Actualiza las reglas globales de compensación comercial en saas_settings.
     */
    public function updateGlobalCompensationRules(UpdateSaasCompensationRulesRequest $request): JsonResponse
    {
        $user = $request->user();
        $updated = $this->compensationService->updateGlobalRules(
            $request->validated(),
            $user?->id ? (int) $user->id : null
        );

        return response()->json([
            'message' => 'Reglas globales de compensación actualizadas exitosamente.',
            'data' => $updated,
        ]);
    }

    /**
     * Detalle de un vendedor SaaS.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->getSellerById($id);
            if ($denied = $this->authorizeSellerScope($request, $seller)) {
                return $denied;
            }

            return response()->json([
                'data' => new SaasSellerResource($seller),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Crear un nuevo vendedor SaaS (y opcionalmente su usuario de acceso).
     */
    public function store(StoreSaasSellerRequest $request): JsonResponse
    {
        try {
            $seller = $this->sellerService->createSeller($request->validated());

            return response()->json([
                'message' => 'Vendedor creado exitosamente.',
                'data' => new SaasSellerResource($seller),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Actualizar un vendedor SaaS existente.
     */
    public function update(UpdateSaasSellerRequest $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->updateSeller($id, $request->validated());

            return response()->json([
                'message' => 'Vendedor actualizado exitosamente.',
                'data' => new SaasSellerResource($seller),
            ]);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Restablecer la contraseña del usuario de acceso vinculado a un vendedor.
     */
    public function resetAccessPassword(ResetSaasSellerPasswordRequest $request, int $id): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $this->sellerService->resetSellerAccessPassword(
                $id,
                isset($validated['password']) ? (string) $validated['password'] : null,
                (bool) ($validated['generate_password'] ?? empty($validated['password']))
            );

            return response()->json([
                'message' => 'Contraseña de acceso actualizada exitosamente.',
                'data' => $result,
            ]);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Resumen de métricas de cartera y estimación de compensación comercial del vendedor.
     */
    public function compensationSummary(Request $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->getSellerById($id);
            if ($denied = $this->authorizeSellerScope($request, $seller)) {
                return $denied;
            }

            $period = $request->input('period');
            $validatedRouteDays = max(0, (int) $request->input('validated_route_days', 0));
            $summary = $this->sellerService->getSellerCompensationSummary(
                $id,
                $period ? (string) $period : null,
                $validatedRouteDays
            );

            return response()->json([
                'data' => $summary,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Eliminar lógicamente un vendedor SaaS.
     */
    public function destroy(int $id): JsonResponse
    {
        try {
            $this->sellerService->deleteSeller($id);

            return response()->json([
                'message' => 'Vendedor eliminado exitosamente.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Cartera paginada de tenants asignados a un vendedor.
     */
    public function portfolio(Request $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->getSellerById($id);
            if ($denied = $this->authorizeSellerScope($request, $seller)) {
                return $denied;
            }

            $perPage = (int) $request->input('per_page', 25);
            $paginator = $this->sellerService->getSellerPortfolio($id, $perPage);

            return TenantResource::collection($paginator)->response();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Asignar o reasignar un tenant a un vendedor dejando bitácora auditable.
     */
    public function assignTenant(AssignTenantSellerRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $user = $request->user();
            $assignment = $this->sellerService->assignTenantToSeller(
                (string) $validated['tenant_id'],
                isset($validated['seller_id']) ? (int) $validated['seller_id'] : null,
                $validated['reason'] ?? null,
                $user?->id ? (int) $user->id : null,
                $user?->username ?? $user?->name ?? $user?->email
            );

            return response()->json([
                'message' => 'Cartera del cliente actualizada exitosamente.',
                'data' => new SaasSellerAssignmentResource($assignment),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Historial paginado de asignaciones y reasignaciones de cartera.
     */
    public function assignmentHistory(Request $request): JsonResponse
    {
        $filters = [
            'tenant_id' => $request->input('tenant_id'),
            'seller_id' => $request->input('seller_id'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->sellerService->getAssignmentHistory($filters, $perPage);

        return SaasSellerAssignmentResource::collection($paginator)->response();
    }

    /**
     * Wallet del vendedor autenticado: saldos y listado paginado de comisiones por concepto.
     */
    public function meWallet(Request $request): JsonResponse
    {
        ['seller' => $seller, 'error' => $error] = $this->resolveAuthenticatedSeller($request);
        if ($error) {
            return $error;
        }

        $filters = [
            'status' => $request->input('status'),
            'concept' => $request->input('concept'),
            'period' => $request->input('period'),
            'search' => $request->input('search'),
        ];
        $perPage = max(1, min((int) $request->input('per_page', 25), 100));

        $result = $this->commissionService->getWalletForSeller((int) $seller->id, $filters, $perPage);

        return SaasSellerCommissionResource::collection($result['paginator'])
            ->additional([
                'seller' => $result['seller'],
                'summary' => $result['summary'],
            ])
            ->response();
    }

    /**
     * Generar o corregir de forma idempotente todas las comisiones pendientes (históricas y actuales).
     */
    public function generatePendingCommissions(GeneratePendingCommissionsRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $sellerId = isset($validated['seller_id']) ? (int) $validated['seller_id'] : null;
            $recalculate = (bool) ($validated['recalculate'] ?? false);
            $result = $this->commissionService->generatePendingCommissions($sellerId, $recalculate);

            $message = $recalculate
                ? 'Comisiones pendientes recalculadas y corregidas correctamente.'
                : 'Comisiones pendientes generadas correctamente.';

            return response()->json([
                'message' => $message,
                'data' => $result,
            ]);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Desglose paginado de comisiones pendientes por cobrar (cliente, monto, concepto) de un vendedor.
     */
    public function pendingCommissions(Request $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->getSellerById($id);
            if ($denied = $this->authorizeSellerScope($request, $seller)) {
                return $denied;
            }

            $filters = [
                'concept' => $request->input('concept'),
                'period' => $request->input('period'),
                'search' => $request->input('search'),
            ];
            $perPage = max(1, min((int) $request->input('per_page', 25), 100));

            $result = $this->commissionService->getPendingForSeller((int) $seller->id, $filters, $perPage);

            return SaasSellerCommissionResource::collection($result['paginator'])
                ->additional([
                    'seller' => $result['seller'],
                    'summary' => $result['summary'],
                ])
                ->response();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Historial global paginado de cobros/liquidaciones de comisiones (exclusivo Admin).
     */
    public function allPayouts(Request $request): JsonResponse
    {
        $filters = [
            'seller_id' => $request->input('seller_id'),
            'payment_method' => $request->input('payment_method'),
            'from' => $request->input('from'),
            'to' => $request->input('to'),
            'search' => $request->input('search'),
        ];
        $perPage = max(1, min((int) $request->input('per_page', 25), 100));

        $result = $this->payoutService->getPaginatedPayouts($filters, $perPage);

        return SaasSellerPayoutResource::collection($result['paginator'])
            ->additional(['meta' => ['paid_total_usd' => $result['paid_total_usd']]])
            ->response();
    }

    /**
     * Historial paginado de liquidaciones de comisiones pagadas a un vendedor (exclusivo Admin).
     */
    public function payouts(Request $request, int $id): JsonResponse
    {
        try {
            $seller = $this->sellerService->getSellerById($id);
            $filters = [
                'seller_id' => (int) $seller->id,
                'payment_method' => $request->input('payment_method'),
                'from' => $request->input('from'),
                'to' => $request->input('to'),
            ];
            $perPage = max(1, min((int) $request->input('per_page', 15), 100));

            $result = $this->payoutService->getPaginatedPayouts($filters, $perPage);

            return SaasSellerPayoutResource::collection($result['paginator'])
                ->additional(['meta' => ['paid_total_usd' => $result['paid_total_usd']]])
                ->response();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Registrar pago/liquidación de comisiones a un vendedor y generar gasto + egreso automáticamente.
     */
    public function storePayout(StoreSaasSellerPayoutRequest $request, int $id): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $payout = $this->payoutService->createPayout($id, $request->validated(), $userId);

            return response()->json([
                'message' => 'Pago al vendedor registrado y contabilizado como gasto y egreso.',
                'data' => new SaasSellerPayoutResource($payout),
            ], 201);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Eliminar una liquidación de vendedor y revertir su gasto/egreso contable.
     */
    public function destroyPayout(int $id, int $payoutId): JsonResponse
    {
        try {
            $this->payoutService->deletePayout($id, $payoutId);

            return response()->json([
                'message' => 'Liquidación eliminada y gasto/egreso revertido.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }
}
