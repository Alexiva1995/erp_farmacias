<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Central;

use App\Contracts\Tenancy\SaasInvoiceServiceInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Central\GenerateSaasRecurringInvoicesRequest;
use App\Http\Requests\Central\MarkReferencePaidSaasInvoiceRequest;
use App\Http\Requests\Central\StoreSaasInvoicePaymentRequest;
use App\Http\Requests\Central\StoreSaasInvoiceRequest;
use App\Http\Requests\Central\VoidSaasInvoiceRequest;
use App\Http\Resources\Central\SaasInvoiceResource;
use App\Http\Resources\Central\SaasSubscriptionPaymentResource;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class SaasInvoiceController extends Controller
{
    public function __construct(
        protected SaasInvoiceServiceInterface $invoiceService
    ) {}

    /**
     * Listado paginado de facturas de licencia SaaS.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = [
            'tenant_id' => $request->input('tenant_id'),
            'saas_subscription_id' => $request->input('saas_subscription_id'),
            'seller_id' => $request->input('seller_id'),
            'status' => $request->input('status'),
            'due_from' => $request->input('due_from'),
            'due_to' => $request->input('due_to'),
            'search' => $request->input('search'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->invoiceService->getPaginatedInvoices($filters, $perPage);

        return SaasInvoiceResource::collection($paginator)->response();
    }

    /**
     * Métricas base de cartera (AR, vencido, cobrado y comisiones).
     */
    public function metrics(Request $request): JsonResponse
    {
        $filters = [
            'from' => $request->input('from'),
            'to' => $request->input('to'),
            'seller_id' => $request->input('seller_id'),
        ];

        return response()->json([
            'data' => $this->invoiceService->getPortfolioMetrics($filters),
        ]);
    }

    /**
     * Historial paginado de pagos filtrable por tenant, factura o vendedor.
     */
    public function payments(Request $request): JsonResponse
    {
        $filters = [
            'tenant_id' => $request->input('tenant_id'),
            'saas_invoice_id' => $request->input('saas_invoice_id'),
            'saas_subscription_id' => $request->input('saas_subscription_id'),
            'seller_id' => $request->input('seller_id'),
            'status' => $request->input('status'),
            'paid_from' => $request->input('paid_from'),
            'paid_to' => $request->input('paid_to'),
            'search' => $request->input('search'),
        ];
        $perPage = (int) $request->input('per_page', 25);

        $paginator = $this->invoiceService->getPaginatedPayments($filters, $perPage);

        return SaasSubscriptionPaymentResource::collection($paginator)->response();
    }

    /**
     * Detalle de una factura de licencia SaaS.
     */
    public function show(int $id): JsonResponse
    {
        try {
            $invoice = $this->invoiceService->getInvoiceById($id);

            return response()->json([
                'data' => new SaasInvoiceResource($invoice),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Emitir una factura manual de licencia SaaS.
     */
    public function store(StoreSaasInvoiceRequest $request): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $invoice = $this->invoiceService->createInvoice($request->validated(), $userId);

            return response()->json([
                'message' => 'Factura emitida exitosamente.',
                'data' => new SaasInvoiceResource($invoice),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Emitir facturas recurrentes pendientes para todas las suscripciones elegibles.
     */
    public function generateRecurring(GenerateSaasRecurringInvoicesRequest $request): JsonResponse
    {
        try {
            $validated = $request->validated();
            $daysAhead = (int) ($validated['days_ahead'] ?? 5);
            $dryRun = (bool) ($validated['dry_run'] ?? false);

            $result = $this->invoiceService->generateRecurringInvoices(null, $daysAhead, $dryRun);
            $markedOverdue = 0;

            if (!$dryRun) {
                $overdueResult = $this->invoiceService->markOverdueInvoices();
                $markedOverdue = (int) ($overdueResult['marked_overdue'] ?? 0);
            }

            $result['marked_overdue'] = $markedOverdue;
            $generated = (int) ($result['generated_invoices'] ?? 0);

            $message = $dryRun
                ? "Simulación completada: {$generated} factura(s) por generar."
                : "Proceso completado: {$generated} factura(s) generada(s)"
                    . ($markedOverdue > 0 ? " y {$markedOverdue} marcada(s) como vencida(s)." : '.');

            return response()->json([
                'message' => $message,
                'data' => $result,
            ]);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Corregir en lote las facturas cuya fecha de vencimiento quedó igual al inicio del periodo.
     */
    public function fixDueDates(): JsonResponse
    {
        $result = $this->invoiceService->fixInvoiceDueDates();
        $updated = (int) ($result['updated_due_dates'] ?? 0);
        $restored = (int) ($result['restored_to_pending'] ?? 0);
        $marked = (int) ($result['marked_overdue'] ?? 0);

        return response()->json([
            'message' => "Vencimientos corregidos: {$updated} actualizados, {$restored} devueltos a pendiente, {$marked} marcados vencidos.",
            'data' => $result,
        ]);
    }

    /**
     * Emitir una factura tomando los datos de la suscripción de un tenant o ID de suscripción.
     */
    public function storeFromSubscription(Request $request, string $tenantOrSubscription): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $overrides = $request->only([
                'period_start',
                'period_end',
                'due_date',
                'subtotal_usd',
                'discount_usd',
                'seller_id',
                'seller_name',
                'notes',
            ]);

            $invoice = $this->invoiceService->createInvoiceFromSubscription($tenantOrSubscription, $overrides, $userId);

            return response()->json([
                'message' => 'Factura generada desde suscripción exitosamente.',
                'data' => new SaasInvoiceResource($invoice),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Anular una factura de licencia SaaS sin pagos aprobados.
     */
    public function void(VoidSaasInvoiceRequest $request, int $id): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $reason = $request->validated('reason');
            $invoice = $this->invoiceService->voidInvoice($id, $reason ? (string) $reason : null, $userId);

            return response()->json([
                'message' => 'Factura anulada exitosamente.',
                'data' => new SaasInvoiceResource($invoice),
            ]);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Marcar una factura SaaS como pagada por referencia sin sumar a ingresos ni comisiones.
     */
    public function markReferencePaid(MarkReferencePaidSaasInvoiceRequest $request, int $id): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $reason = $request->validated('reason');
            $invoice = $this->invoiceService->markAsReferencePaid($id, $reason ? (string) $reason : null, $userId);

            return response()->json([
                'message' => 'Factura marcada como pagada por referencia (sin afectar ingresos ni comisiones).',
                'data' => new SaasInvoiceResource($invoice),
            ]);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * Recalcular saldo y estado de una factura de licencia SaaS.
     */
    public function recalculate(int $id): JsonResponse
    {
        try {
            $invoice = $this->invoiceService->recalculateInvoice($id);

            return response()->json([
                'message' => 'Saldos de la factura recalculados.',
                'data' => new SaasInvoiceResource($invoice),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 404);
        }
    }

    /**
     * Registrar un pago total o abono parcial (con comprobante opcional) contra una factura.
     */
    public function storePayment(StoreSaasInvoicePaymentRequest $request, int $id): JsonResponse
    {
        try {
            $userId = $request->user()?->id ? (int) $request->user()->id : null;
            $payment = $this->invoiceService->registerInvoicePayment(
                $id,
                $request->validated(),
                $request->file('proof'),
                $userId
            );

            return response()->json([
                'message' => 'Abono registrado exitosamente.',
                'data' => new SaasSubscriptionPaymentResource($payment),
            ], 201);
        } catch (DomainException | InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
