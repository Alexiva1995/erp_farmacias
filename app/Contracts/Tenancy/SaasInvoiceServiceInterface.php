<?php

declare(strict_types=1);

namespace App\Contracts\Tenancy;

use App\Models\SaasInvoice;
use App\Models\SaasSubscriptionPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;

interface SaasInvoiceServiceInterface
{
    /**
     * Listado paginado de facturas de licencia con filtros.
     *
     * @param array<string, mixed> $filters
     */
    public function getPaginatedInvoices(array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * Obtener detalle de una factura por ID.
     */
    public function getInvoiceById(int $id): SaasInvoice;

    /**
     * Emitir una factura manual o vinculada a una suscripción.
     *
     * @param array<string, mixed> $data
     */
    public function createInvoice(array $data, ?int $userId = null): SaasInvoice;

    /**
     * Emitir una factura tomando los datos de la suscripción de un tenant.
     *
     * @param array<string, mixed> $overrides
     */
    public function createInvoiceFromSubscription(string|int $subscriptionOrTenant, array $overrides = [], ?int $userId = null): SaasInvoice;

    /**
     * Anular una factura sin pagos aprobados.
     */
    public function voidInvoice(int $invoiceId, ?string $reason = null, ?int $userId = null): SaasInvoice;

    /**
     * Marcar una factura como pagada por referencia sin crear pagos ni afectar ingresos o comisiones.
     */
    public function markAsReferencePaid(int $invoiceId, ?string $reason = null, ?int $userId = null): SaasInvoice;

    /**
     * Recalcular saldo pagado, pendiente y estado de una factura desde sus pagos aprobados.
     */
    public function recalculateInvoice(int $invoiceId): SaasInvoice;

    /**
     * Corrige en lote las facturas cuya fecha de vencimiento quedó igual al inicio del periodo y recalcula estados.
     *
     * @return array{updated_due_dates: int, restored_to_pending: int, marked_overdue: int}
     */
    public function fixInvoiceDueDates(): array;

    /**
     * Marcar como vencidas (overdue) las facturas pendientes cuya fecha límite ya expiró.
     *
     * @return array{marked_overdue: int, reference_date: string}
     */
    public function markOverdueInvoices(?\Carbon\Carbon $referenceDate = null): array;

    /**
     * Generar automáticamente facturas pendientes por cada periodo vencido o próximo a vencer (con anticipación configurable).
     *
     * @return array{evaluated_subscriptions: int, generated_invoices: int, skipped_subscriptions: int, reference_date: string, cutoff_date: string, dry_run: bool}
     */
    public function generateRecurringInvoices(?\Carbon\Carbon $referenceDate = null, int $daysAhead = 5, bool $dryRun = false): array;

    /**
     * Registrar un pago total o abono parcial contra una factura de licencia.
     *
     * @param array<string, mixed> $data
     */
    public function registerInvoicePayment(
        int $invoiceId,
        array $data,
        ?UploadedFile $proofFile = null,
        ?int $userId = null
    ): SaasSubscriptionPayment;

    /**
     * Consultar historial paginado de pagos filtrable por tenant, factura o vendedor.
     *
     * @param array<string, mixed> $filters
     */
    public function getPaginatedPayments(array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * Determina si los pagos de una factura corresponden al primer mes ('first_month') o a un ciclo recurrente ('recurring').
     */
    public function resolvePaymentCycleType(SaasInvoice $invoice): string;

    /**
     * Calcular métricas base de cartera (AR, vencido, cobrado en periodo y comisiones).
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function getPortfolioMetrics(array $filters = []): array;
}
