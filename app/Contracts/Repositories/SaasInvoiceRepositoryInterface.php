<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\SaasInvoice;
use App\Models\SaasSubscriptionPayment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface SaasInvoiceRepositoryInterface
{
    /**
     * Listado paginado de facturas de licencia SaaS con filtros opcionales.
     *
     * @param array<string, mixed> $filters
     */
    public function paginate(array $filters = [], int $perPage = 25): LengthAwarePaginator;

    /**
     * Buscar factura por ID con sus relaciones principales.
     */
    public function findById(int $id): ?SaasInvoice;

    /**
     * Crear una nueva factura de licencia.
     *
     * @param array<string, mixed> $data
     */
    public function create(array $data): SaasInvoice;

    /**
     * Actualizar una factura existente.
     *
     * @param array<string, mixed> $data
     */
    public function update(SaasInvoice $invoice, array $data): SaasInvoice;

    /**
     * Registrar un pago/abono vinculado a una factura.
     *
     * @param array<string, mixed> $data
     */
    public function createPayment(array $data): SaasSubscriptionPayment;

    /**
     * Historial paginado de pagos filtrable por tenant, factura o vendedor.
     *
     * @param array<string, mixed> $filters
     */
    public function paginatePayments(array $filters = [], int $perPage = 25): LengthAwarePaginator;
}
