<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\ExchangeRate;
use App\Models\InvoicePayment;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Helpers\ApiResponse;
use App\Models\Transaction;
use App\TransactionType;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Http\Resources\Finances\PendingPaymentGroupResource;
use App\Http\Resources\Finances\PaymentHistoryResource;
use App\Http\Requests\PendingPayments\ProcessPaymentRequest;
use App\Http\Requests\PendingPayments\UploadReceiptRequest;
use App\Http\Requests\PendingPayments\GetPaidAmountRequest;
use App\Http\Requests\PendingPayments\GetCreditoFiscalRequest;
use App\Http\Requests\PendingPayments\GetExpensesHistoryRequest;
use App\Http\Requests\PendingPayments\UpdatePaymentDateRequest;
use App\Http\Requests\PendingPayments\ResendPaymentToPortalRequest;
use App\Http\Requests\PendingPayments\ResendPaymentEmailRequest;
use App\Http\Requests\PendingPayments\BulkUpdateInvoiceStatusRequest;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Mail;
use App\Mail\SupplierPaymentReceiptMail;

use App\Services\PendingPayments\PaymentHistoryService;

class PendingPaymentsController extends Controller
{
    protected PaymentHistoryService $paymentHistoryService;

    public function __construct(PaymentHistoryService $paymentHistoryService)
    {
        $this->paymentHistoryService = $paymentHistoryService;
    }
    /**
     * Calcular monto en USD usando la tabla exchange_rates
     */
    private function calculateUSD($amount, $currency)
    {
        if ($currency === 'USD') {
            return (float) $amount;
        }

        // Mapear moneda para buscar en exchange_rates
        $currencyCode = $currency === 'Bs' ? 'BS' : $currency;

        $exchangeRate = ExchangeRate::where('currency_code', $currencyCode)->first();

        if (!$exchangeRate) {
            return 0;
        }

        return round((float) $amount / (float) $exchangeRate->rate, 2);
    }

    /**
     * Calcular monto en BS usando la tabla exchange_rates
     */
    private function calculateBS($amount, $currency)
    {
        if ($currency === 'Bs') {
            return (float) $amount;
        }

        $exchangeRate = ExchangeRate::where('currency_code', $currency)->first();

        if (!$exchangeRate) {
            return 0;
        }

        return round((float) $amount / (float) $exchangeRate->rate, 2);
    }

    private function getBsExchange($currency)
    {
        $exchangeRate = ExchangeRate::where('currency_code', $currency)->first();

        if (!$exchangeRate) {
            return 0;
        }

        return round((float) $exchangeRate->rate, 2);
    }

    /**
     * Obtener facturas pendientes de pago agrupadas por proveedor y fecha
     */
    public function index(Request $request, \App\Services\PendingPayments\PendingPaymentsService $service): JsonResponse
    {
        try {
            $invoices = $service->getPendingInvoices($request->all());
            $groupedInvoices = $service->getGroupedPendingPayments($invoices);

            $invoicesBs = $invoices->where('currency', 'Bs');
            $invoicesUsd = $invoices->where('currency', 'USD');
            $invoicesCop = $invoices->where('currency', 'COP');

            $totalBs = $invoicesBs->sum('total_amount');
            $totalUsd = $invoicesUsd->sum('total_amount');
            $totalCop = $invoicesCop->sum('total_amount');
            $totalUsdConverted = $invoices->sum('total_usd');

            return ApiResponse::success([
                'pending_payments' => PendingPaymentGroupResource::collection($groupedInvoices),
                'total_groups' => $groupedInvoices->count(),
                'total_suppliers' => $groupedInvoices->unique('supplier_id')->count(),
                'total_amount' => $totalUsdConverted,
                'totals_by_currency' => [
                    'bs' => [
                        'amount' => $totalBs,
                        'count' => $invoicesBs->count()
                    ],
                    'usd' => [
                        'amount' => $totalUsd,
                        'count' => $invoicesUsd->count()
                    ],
                    'cop' => [
                        'amount' => $totalCop,
                        'count' => $invoicesCop->count()
                    ],
                    'usd_converted' => $totalUsdConverted
                ]
            ], 'Facturas pendientes obtenidas exitosamente');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al obtener las facturas pendientes: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Obtener facturas pendientes de un proveedor específico
     */
    public function getSupplierInvoices(Request $request, int $supplierId): JsonResponse
    {
        try {
            $invoices = Invoice::with(['supplier'])
                ->where('supplier_id', $supplierId)
                ->whereIn('status', ['pending', 'loaded', 'to_order'])
                ->whereNotNull('payment_date')
                ->where(function ($q) {
                    $q->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })
                ->orderBy('payment_date', 'asc')
                ->get();

            if ($invoices->isEmpty()) {
                return ApiResponse::error('No se encontraron facturas pendientes para este proveedor', 404);
            }

            return ApiResponse::success([
                'supplier' => $invoices->first()->supplier,
                'invoices' => $invoices->map(function ($invoice) {
                    return [
                        'id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'control_number' => $invoice->control_number,
                        'total_amount' => $invoice->total_amount,
                        'currency' => $invoice->currency,
                        'exp_date' => $invoice->exp_date,
                        'payment_date' => $invoice->payment_date,
                        'status' => $invoice->status,
                    ];
                }),
                'total_amount' => $invoices->sum('total_amount')
            ], 'Facturas del proveedor obtenidas exitosamente');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al obtener las facturas del proveedor: ' . $e->getMessage(), 500);
        }
    }

    public function processPayment(ProcessPaymentRequest $request): JsonResponse
    {
        // Validación adicional específica para payment_type
        if (empty($request->payment_type) || !in_array($request->payment_type, ['full', 'partial'])) {
            Log::error('ProcessPayment - Payment Type Missing:', [
                'payment_type_received' => $request->payment_type,
                'all_request_data' => $request->all()
            ]);
            return ApiResponse::error('El tipo de pago es requerido y debe ser "Pago Completo" o "Pago Parcial"', 400);
        }

        try {

            // 1. Obtener y verificar facturas por ID o número de factura
            $invoiceIds = (array) $request->input('invoice_ids', []);
            $invoiceNumbers = (array) $request->input('invoice_numbers', []);

            $invoicesQuery = Invoice::with(['supplier']);
            if (!empty($invoiceIds) && !empty($invoiceNumbers)) {
                $invoicesQuery->where(function ($q) use ($invoiceIds, $invoiceNumbers) {
                    $q->whereIn('id', $invoiceIds)
                      ->orWhereIn('invoice_number', $invoiceNumbers);
                });
            } elseif (!empty($invoiceIds)) {
                $invoicesQuery->whereIn('id', $invoiceIds);
            } elseif (!empty($invoiceNumbers)) {
                $invoicesQuery->whereIn('invoice_number', $invoiceNumbers);
            } else {
                return ApiResponse::error('Debe seleccionar al menos una factura para procesar el pago.', 400);
            }

            $invoices = $invoicesQuery->get();

            if ($invoices->isEmpty()) {
                return ApiResponse::error('No se encontraron las facturas seleccionadas en el sistema.', 404);
            }

            $resolvedInvoiceIds = $invoices->pluck('id')->toArray();

            foreach ($invoices as $invoice) {
                if ($invoice->status_payment === 1) {
                    return ApiResponse::error(
                        "La factura {$invoice->invoice_number} ya está pagada",
                        400
                    );
                }
            }

            // 2. Verificar duplicados (versión mejorada para pagos parciales)
            if ($request->payment_type === 'partial') {
                if (!empty($request->reference)) {
                    $duplicatePayment = InvoicePayment::where('amount', $request->payment_amount)
                        ->where('payment_date', $request->payment_date)
                        ->where('payment_method', $request->payment_currency)
                        ->where('reference', $request->reference)
                        ->whereHas('invoices', function ($query) use ($resolvedInvoiceIds) {
                            $query->whereIn('id', $resolvedInvoiceIds);
                        })
                        ->first();

                    if ($duplicatePayment) {
                        return ApiResponse::error(
                            'Ya existe un pago idéntico registrado para estas facturas con la misma referencia. Por favor, usa una referencia diferente.',
                            400
                        );
                    }
                }
            } else {
                $duplicatePayment = InvoicePayment::where('amount', $request->payment_amount)
                    ->where('payment_date', $request->payment_date)
                    ->where('payment_method', $request->payment_currency)
                    ->whereHas('invoices', function ($query) use ($resolvedInvoiceIds) {
                        $query->whereIn('id', $resolvedInvoiceIds);
                    })
                    ->first();

                if ($duplicatePayment) {
                    return ApiResponse::error(
                        'Ya existe un pago idéntico registrado para estas facturas. Por favor, verifica los datos.',
                        400
                    );
                }
            }

            DB::beginTransaction();

            // 3. Filtrar facturas válidas para pago (cualquiera no pagada completamente)
            $invoices = $invoices->filter(function ($invoice) {
                return (is_null($invoice->status_payment) || $invoice->status_payment !== 1);
            });

            if ($invoices->isEmpty()) {
                return ApiResponse::error('No se encontraron facturas válidas para procesar', 404);
            }

            // 2. Normalizar código de moneda y obtener tasa de cambio
            $normalizedCurrency = $this->normalizeCurrencyCode($request->payment_currency);
            $rateCurrency = ($normalizedCurrency === 'COP') ? 'COPC' : $normalizedCurrency;
            $exchangeRate = ExchangeRate::where('currency_code', $rateCurrency)->first();
            if (!$exchangeRate && $normalizedCurrency !== 'USD') {
                return ApiResponse::error('No se encontró tasa de cambio para la moneda seleccionada', 400);
            }

            // Calcular el total de las facturas en USD usando cálculo dinámico
            $totalInvoiceAmount = 0;
            foreach ($invoices as $invoice) {
                $totalInvoiceAmount += $this->calculateUSD($invoice->total_amount, $invoice->currency);
            }

            // 3. Calcular monto en USD según la moneda de pago
            if ($normalizedCurrency === 'USD') {
                // Si el pago es en USD, usar directamente el monto del formulario
                $amountUSD = $request->payment_amount;
            } else {
                // Si el pago es en otra moneda, convertir a USD usando la tasa de cambio
                $amountUSD = round($request->payment_amount / $exchangeRate->rate, 2);
            }



            // CORRECCIÓN ISSUE #2: Validaciones flexibles para montos
            // El usuario puede pagar cualquier monto (más o menos que el total)
            // Solo validamos que sea un monto positivo válido

            if ($amountUSD <= 0) {
                return ApiResponse::error(
                    'El monto debe ser mayor a 0',
                    400
                );
            }

            // 4. Crear registro en invoice_payments usando campos existentes y de origen
            $reference = $request->reference ?? null;
            $sourceCurrency = $request->filled('source_currency') ? $this->normalizeCurrencyCode($request->source_currency) : $normalizedCurrency;
            $sourceAmount = $request->filled('source_amount') ? (float) $request->source_amount : (float) $request->payment_amount;
            $exchangeRateApplied = $request->filled('exchange_rate_applied') ? (float) $request->exchange_rate_applied : ($exchangeRate->rate ?? 1);

            $payment = InvoicePayment::create([
                'payment_date' => $request->payment_date,
                'amount' => $request->payment_amount,
                'source_amount' => $sourceAmount,
                'source_currency' => $sourceCurrency,
                'exchange_rate_applied' => $exchangeRateApplied,
                'payment_method' => $normalizedCurrency, // Moneda de liquidación al proveedor
                'reference' => $reference,
                'status' => 'paid',
                'payment_by' => auth()->id(),
                'photo_url' => $request->photo_url,
                'method' => $request->payment_method
            ]);

            // 5. Crear relaciones en tabla pivot
            foreach ($resolvedInvoiceIds as $invoiceId) {
                DB::table('invoice_payment_invoice')->insert([
                    'payment_id' => $payment->id,
                    'invoice_id' => $invoiceId,
                ]);
            }

            // Sincronización automática inter-tenant si el proveedor es una Droguería en este ecosistema ERP
            try {
                app(\App\Services\Tenancy\InterTenantB2BBridgeService::class)
                    ->syncPaymentFromPharmacyToDrogueria($payment, $resolvedInvoiceIds);
            } catch (\Throwable $bridgeEx) {
                \Illuminate\Support\Facades\Log::warning("[InterTenantSync] Falló puente B2B automático: " . $bridgeEx->getMessage());
            }

            // 6. Determinar estado de pago (Respetar la decisión del usuario en el checkbox)
            if ($request->payment_type === 'full') {
                $paymentStatus = 1; // Pago Completo: se liquida la factura
            } else {
                $paymentStatus = $this->determinePaymentStatusCorrected($resolvedInvoiceIds, $amountUSD, $totalInvoiceAmount);
            }

            // Preparar datos de actualización
            $updateData = [
                'status' => 'ordered', // Mantener status compatible con query Por Pagar
                'status_payment' => $paymentStatus,
                'updated_at' => now(),
            ];

            // SOLO actualizar la fecha de pago de la factura si el pago es COMPLETO
            if ($paymentStatus === 1) {
                $updateData['payment_date'] = $request->payment_date;
            }

            Invoice::whereIn('id', $resolvedInvoiceIds)->update($updateData);

            // 7. Crear expense
            $this->createExpense($invoices, $payment, false);

            // 8. Guardar pago para mostrar en cierre de caja (con detalle multimoneda si hubo conversión)
            $sourceCurrency = $request->filled('source_currency') ? $this->normalizeCurrencyCode($request->source_currency) : $normalizedCurrency;
            $sourceAmount = $request->filled('source_amount') ? (float) $request->source_amount : (float) $request->payment_amount;
            $exchangeRateApplied = $request->filled('exchange_rate_applied') ? (float) $request->exchange_rate_applied : ($exchangeRate->rate ?? 1);

            $txDescription = "Pago factura(s) # {$invoices->pluck('invoice_number')->join(', ')} {$invoices->first()->supplier->name}";
            if ($sourceCurrency !== $normalizedCurrency) {
                $txDescription .= " (Origen: {$sourceAmount} {$sourceCurrency} @ Tasa {$exchangeRateApplied})";
            }

            Transaction::create([
                'user_id' => auth()->id(),
                'category_id' => ExpenseCategory::firstOrCreate(['name' => 'Pagos de Facturas'])->id,
                'exchange_rate' => $exchangeRateApplied,
                'description' => substr($txDescription, 0, 1000),
                'currency' => $sourceCurrency,
                'type' => $payment->method,
                'amount' => $sourceAmount,
                'movement_type' => 'OUT',
                'transaction_date' => $request->payment_date,
            ]);

            DB::commit();

            $submissionMessage = '';
            $portalWarning = '';

            // 9. Si el proveedor es Dronena y se indicó banco/referencia, reportar el pago automáticamente en el portal
            $dronenaResult = null;
            $supplierName = strtoupper($invoices->first()?->supplier?->name ?? '');
            $supplierId = $invoices->first()?->supplier_id;
            if ((str_contains($supplierName, 'DRONENA') || str_contains($supplierName, 'NENA') || $supplierId === 1010) && !empty($request->reference)) {
                try {
                    $dronenaService = app(\App\Contracts\Suppliers\DronenaScraperServiceInterface::class);
                    $dronenaResult = $dronenaService->submitPayment(
                        $invoices->pluck('invoice_number')->toArray(),
                        (float) $request->payment_amount,
                        (string) $request->reference,
                        (string) ($request->destination_bank ?? '0134:01340326153261014466'),
                        $request->payment_date,
                        $request->photo_url
                    );
                    if (!empty($dronenaResult['success'])) {
                        $submissionMessage .= ' y reportado en Dronena';
                    } elseif (!empty($dronenaResult['message'])) {
                        $portalWarning .= ' (Advertencia Dronena: ' . $dronenaResult['message'] . ')';
                    }
                } catch (\Throwable $dEx) {
                    Log::warning('[PendingPayments] Error reportando pago en Dronena: ' . $dEx->getMessage());
                    $portalWarning .= ' (Error conexión Dronena)';
                }
            }

            // 10. Si el proveedor es Cobeca / Mafarta y se indicó banco/referencia, reportar el pago automáticamente en el portal SIC
            $mafartaResult = null;
            if ((str_contains($supplierName, 'MAFARTA') || str_contains($supplierName, 'COBECA') || $supplierId === 1011 || $supplierId === 23) && !empty($request->reference)) {
                try {
                    $mafartaService = app(\App\Contracts\Suppliers\MafartaScraperServiceInterface::class);
                    $mafartaResult = $mafartaService->submitPayment(
                        $invoices->pluck('invoice_number')->toArray(),
                        (float) $request->payment_amount,
                        (string) $request->reference,
                        (string) ($request->destination_bank ?: '01020219190006814326'),
                        $request->payment_date,
                        $request->photo_url,
                        (string) ($request->id_type ?? 'V'),
                        (string) ($request->id_number ?? '24150980')
                    );
                    if (!empty($mafartaResult['success'])) {
                        $submissionMessage .= ' y reportado en Cobeca/Mafarta';
                    } elseif (!empty($mafartaResult['message'])) {
                        $portalWarning .= ' (Advertencia Cobeca/Mafarta: ' . $mafartaResult['message'] . ')';
                    }
                } catch (\Throwable $mEx) {
                    Log::warning('[PendingPayments] Error reportando pago en Cobeca/Mafarta: ' . $mEx->getMessage());
                    $portalWarning .= ' (Error conexión Cobeca/Mafarta)';
                }
            }

            // 11. Si el proveedor es Cristmedicals / Cristalmedicals y se indicó referencia, reportar el pago automáticamente en el portal
            $cristmedicalsResult = null;
            if ((str_contains($supplierName, 'CRIST') || str_contains($supplierName, 'CRISTALMEDICALS') || $supplierId === 1002) && !empty($request->reference)) {
                try {
                    $cristmedicalsService = app(\App\Contracts\Suppliers\CristmedicalsScraperServiceInterface::class);
                    $cristmedicalsResult = $cristmedicalsService->submitPayment(
                        $invoices->pluck('invoice_number')->toArray(),
                        (float) $request->payment_amount,
                        (string) $request->reference,
                        (string) ($request->destination_bank ?? '30'),
                        $request->payment_date
                    );
                    if (!empty($cristmedicalsResult['success'])) {
                        $submissionMessage .= ' y reportado en Cristmedicals';
                    } elseif (!empty($cristmedicalsResult['message'])) {
                        $portalWarning .= ' (Advertencia Cristmedicals: ' . $cristmedicalsResult['message'] . ')';
                    }
                } catch (\Throwable $cEx) {
                    Log::warning('[PendingPayments] Error reportando pago en Cristmedicals: ' . $cEx->getMessage());
                    $portalWarning .= ' (Error conexión Cristmedicals)';
                }
            }

            // 12. Si el proveedor es Droguería Mega (Dromega) y se indicó referencia, reportar el pago automáticamente en el portal
            $dromegaResult = null;
            if ((str_contains($supplierName, 'DROMEGA') || str_contains($supplierName, 'MEGA') || $supplierId === 1005) && !empty($request->reference)) {
                try {
                    $dromegaService = app(\App\Contracts\Suppliers\DromegaScraperServiceInterface::class);
                    $dromegaResult = $dromegaService->submitPayment(
                        $invoices->pluck('invoice_number')->toArray(),
                        (float) $request->payment_amount,
                        (string) $request->reference,
                        (string) ($request->destination_bank ?? 'C1051'),
                        $request->payment_date,
                        $request->photo_url
                    );
                    if (!empty($dromegaResult['success'])) {
                        $submissionMessage .= ' y reportado en Droguería Mega';
                    } elseif (!empty($dromegaResult['message'])) {
                        $portalWarning .= ' (Advertencia Droguería Mega: ' . $dromegaResult['message'] . ')';
                    }
                } catch (\Throwable $dmEx) {
                    Log::warning('[PendingPayments] Error reportando pago en Droguería Mega: ' . $dmEx->getMessage());
                    $portalWarning .= ' (Error conexión Droguería Mega)';
                }
            }

            // 13. Envío de correo de soporte de pago al proveedor si tiene correo configurado
            $emailSent = false;
            $supplier = $invoices->first()?->supplier;
            $paymentEmail = $supplier?->payment_email ?? $supplier?->email;

            if (!empty($paymentEmail)) {
                $ecommerceMailService = app(\App\Services\Ecommerce\EcommerceMailService::class);
            if (!$ecommerceMailService->isMailConfigured()) {
                Log::info("[PendingPayments] Envío de correo a {$paymentEmail} omitido: El servidor de correo no está configurado en esta instalación.");
                $portalWarning .= " (Servidor de correo no configurado en esta instalación)";
            } else {
                $ecommerceMailService->applySmtpConfiguration();
                try {
                    $paymentPayload = [
                        'payment_date'          => $request->payment_date,
                        'payment_method'        => $request->payment_method,
                        'payment_amount'        => (float) $request->payment_amount,
                        'payment_currency'      => $request->payment_currency,
                        'reference'             => $request->reference,
                        'destination_bank'      => $request->destination_bank,
                        'source_amount'         => $request->source_amount,
                        'source_currency'       => $request->source_currency,
                        'exchange_rate_applied' => $request->exchange_rate_applied,
                    ];

                    Mail::to($paymentEmail)->send(
                        new SupplierPaymentReceiptMail(
                            $supplier,
                            $invoices,
                            $paymentPayload,
                            $request->photo_url
                        )
                    );
                    $emailSent = true;
                    Log::info("[PendingPayments] Comprobante de pago enviado a {$paymentEmail} (Proveedor: {$supplier->name})");
                } catch (\Throwable $mailEx) {
                    Log::error("[PendingPayments] Error enviando correo de pago a {$paymentEmail}: " . $mailEx->getMessage());
                    $portalWarning .= " (No se pudo enviar correo a {$paymentEmail}: " . $mailEx->getMessage() . ")";
                }
                }
            } else {
                $portalWarning .= " (Proveedor sin correo configurado)";
            }

            if ($emailSent) {
                $submissionMessage .= " y notificado por correo a {$paymentEmail}";
            }

            return ApiResponse::success([
                'payment_id' => $payment->id,
                'email_sent' => $emailSent,
                'payment_email' => $paymentEmail,
                'processed_invoices' => $request->invoice_ids,
                'payment_type' => $request->payment_type,
                'amount_paid' => $request->payment_amount,
                'currency' => $request->payment_currency,
                'amount_usd' => $amountUSD,
                'exchange_rate' => $exchangeRate->rate ?? 1,
                'payment_status' => $paymentStatus,
                'total_invoice_amount' => $totalInvoiceAmount,
                'remaining_amount' => $totalInvoiceAmount - $amountUSD,
                'dronena_submission' => $dronenaResult,
                'mafarta_submission' => $mafartaResult,
                'cristmedicals_submission' => $cristmedicalsResult,
                'dromega_submission' => $dromegaResult,
            ], 'Pago procesado' . $submissionMessage . $portalWarning);
        } catch (\Exception $e) {
            DB::rollBack();
            return ApiResponse::error('Error al procesar el pago: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Reenviar un pago registrado previamente al portal oficial del proveedor (Cobeca/Mafarta, Dronena, Cristmedicals, Dromega).
     */
    public function resendPaymentToPortal(ResendPaymentToPortalRequest $request): JsonResponse
    {
        try {
            $payment = InvoicePayment::with(['invoices.supplier'])->find($request->payment_id);
            if (!$payment) {
                return ApiResponse::error('El pago no fue encontrado en el sistema.', 404);
            }

            $invoices = $payment->invoices;
            if ($invoices->isEmpty()) {
                return ApiResponse::error('El pago no tiene facturas asociadas para reenviar.', 422);
            }

            // Actualizar referencia si el usuario ingresó una nueva
            if ($request->filled('reference') && $request->reference !== $payment->reference) {
                $payment->update(['reference' => $request->reference]);
            }

            $reference = $request->input('reference', $payment->reference);
            $destinationBank = $request->input('destination_bank');
            $paymentDate = $payment->payment_date ? ($payment->payment_date instanceof \DateTimeInterface ? $payment->payment_date->format('Y-m-d') : substr((string)$payment->payment_date, 0, 10)) : now()->toDateString();
            $photoUrl = $payment->photo_url;
            $paymentAmount = (float) $payment->amount;
            $invoiceNumbers = $invoices->pluck('invoice_number')->toArray();

            $supplierName = strtoupper($invoices->first()?->supplier?->name ?? '');
            $supplierId = $invoices->first()?->supplier_id;

            $result = null;

            // 1. Cobeca / Mafarta
            if (str_contains($supplierName, 'MAFARTA') || str_contains($supplierName, 'COBECA') || $supplierId === 1011 || $supplierId === 23) {
                $mafartaService = app(\App\Contracts\Suppliers\MafartaScraperServiceInterface::class);
                $result = $mafartaService->submitPayment(
                    $invoiceNumbers,
                    $paymentAmount,
                    (string) ($reference ?? '000000'),
                    (string) ($destinationBank ?: '01020219190006814326'),
                    $paymentDate,
                    $photoUrl,
                    (string) ($request->input('id_type', 'V')),
                    (string) ($request->input('id_number', '24150980'))
                );
            }
            // 2. Dronena
            elseif (str_contains($supplierName, 'DRONENA') || str_contains($supplierName, 'NENA') || $supplierId === 1010) {
                $dronenaService = app(\App\Contracts\Suppliers\DronenaScraperServiceInterface::class);
                $result = $dronenaService->submitPayment(
                    $invoiceNumbers,
                    $paymentAmount,
                    (string) ($reference ?? '000000'),
                    (string) ($destinationBank ?: '0134:01340326153261014466'),
                    $paymentDate,
                    $photoUrl
                );
            }
            // 3. Cristmedicals
            elseif (str_contains($supplierName, 'CRIST') || str_contains($supplierName, 'CRISTALMEDICALS') || $supplierId === 1002) {
                $cristmedicalsService = app(\App\Contracts\Suppliers\CristmedicalsScraperServiceInterface::class);
                $result = $cristmedicalsService->submitPayment(
                    $invoiceNumbers,
                    $paymentAmount,
                    (string) ($reference ?? '000000'),
                    (string) ($destinationBank ?: '30'),
                    $paymentDate
                );
            }
            // 4. Dromega
            elseif (str_contains($supplierName, 'DROMEGA') || str_contains($supplierName, 'MEGA') || $supplierId === 1005) {
                $dromegaService = app(\App\Contracts\Suppliers\DromegaScraperServiceInterface::class);
                $result = $dromegaService->submitPayment(
                    $invoiceNumbers,
                    $paymentAmount,
                    (string) ($reference ?? '000000'),
                    (string) ($destinationBank ?: 'C1051'),
                    $paymentDate,
                    $photoUrl
                );
            } else {
                return ApiResponse::error("El proveedor '{$supplierName}' no cuenta con integración directa de reporte automático por scraper.", 422);
            }

            if (!empty($result['success'])) {
                return ApiResponse::success($result, $result['message'] ?? 'Pago reenviado exitosamente al portal del proveedor.');
            } else {
                return ApiResponse::error($result['message'] ?? 'No se pudo completar el reenvío del pago al portal.', 422, $result ?? []);
            }
        } catch (\Throwable $e) {
            Log::error('Error reenviando pago a portal: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            return ApiResponse::error('Error interno al reenviar pago: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Reenviar notificación de pago y comprobante por correo electrónico al proveedor
     */
    public function resendPaymentEmail(ResendPaymentEmailRequest $request): JsonResponse
    {
        try {
            $payment = InvoicePayment::with(['invoices.supplier'])->find($request->payment_id);
            if (!$payment) {
                return ApiResponse::error('El pago no fue encontrado en el sistema.', 404);
            }

            $invoices = $payment->invoices;
            $supplier = $invoices->first()?->supplier;
            if (!$supplier) {
                return ApiResponse::error('No se encontró el proveedor asociado al pago.', 422);
            }

            $targetEmail = $request->input('email') ?: ($supplier->payment_email ?: $supplier->email);
            if (empty($targetEmail) || !filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
                return ApiResponse::error('El proveedor no tiene un correo electrónico válido configurado.', 422);
            }

            $ecommerceMailService = app(\App\Services\Ecommerce\EcommerceMailService::class);
            if (!$ecommerceMailService->isMailConfigured()) {
                return ApiResponse::error('El servidor de correo no está configurado en esta instalación. Debes configurarlo en Configuración -> Correos.', 422);
            }
            $ecommerceMailService->applySmtpConfiguration();

            $paymentPayload = [
                'payment_date'          => $payment->payment_date ? ($payment->payment_date instanceof \DateTimeInterface ? $payment->payment_date->toDateString() : substr((string)$payment->payment_date, 0, 10)) : now()->toDateString(),
                'payment_method'        => $payment->payment_method,
                'payment_amount'        => (float) $payment->amount,
                'payment_currency'      => $payment->currency ?? $payment->payment_method,
                'reference'             => $payment->reference,
                'destination_bank'      => $payment->method,
                'source_amount'         => (float) $payment->amount,
                'source_currency'       => $payment->currency ?? $payment->payment_method,
                'exchange_rate_applied' => 1,
            ];

            Mail::to($targetEmail)->send(
                new SupplierPaymentReceiptMail(
                    $supplier,
                    $invoices,
                    $paymentPayload,
                    $payment->photo_url
                )
            );

            return ApiResponse::success([
                'sent_to' => $targetEmail,
            ], "Comprobante de pago reenviado exitosamente a {$targetEmail}");
        } catch (\Throwable $e) {
            Log::error('[PendingPayments] Error reenviando correo de pago: ' . $e->getMessage());
            return ApiResponse::error('Error al reenviar correo: ' . $e->getMessage(), 500);
        }
    }


    /**
     * Obtener historial de pagos realizados
     */
    public function getPaymentHistory(Request $request): JsonResponse
    {
        try {
            $perPage = (int) $request->input('itemsPerPage', 15);
            $payments = $this->paymentHistoryService->getPaymentHistory($request->all(), $perPage);
            $this->paymentHistoryService->transformPayments($payments);
            $summaryStats = $this->paymentHistoryService->getSummaryStats($request->all());

            $resourceCollection = PaymentHistoryResource::collection($payments);
            $responseData = $resourceCollection->response()->getData(true);
            $responseData['summary_stats'] = $summaryStats;

            return ApiResponse::success($responseData);
        } catch (\Exception $e) {
            Log::error('Error al obtener historial de pagos: ' . $e->getMessage());
            return ApiResponse::error('Error al obtener el historial de pagos', 500);
        }
    }

    /**
     * Obtener estadísticas de pagos pendientes
     */
    public function getStatistics(): JsonResponse
    {
        try {
            $baseQuery = Invoice::where(function ($q) {
                    $q->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })
                ->whereDate('payment_date', '>=', Carbon::now()->startOfYear());

            $totalPending = $baseQuery->count();
            $totalAmount = $baseQuery->sum('total_amount');

            // Obtener facturas con cálculo dinámico de USD
            $invoices = $baseQuery->get();
            $invoices->transform(function ($invoice) {
                $invoice->total_usd = $this->calculateUSD($invoice->total_amount, $invoice->currency);
                return $invoice;
            });

            // Calcular totales por moneda con USD dinámico
            $byCurrency = $invoices->groupBy('currency')->map(function ($group, $currency) {
                return [
                    'currency' => $currency,
                    'total' => $group->sum('total_amount'),
                    'total_usd' => $group->sum('total_usd'),
                    'count' => $group->count()
                ];
            })->values();

            $bySupplier = Invoice::with('supplier')
                ->where(function ($q) {
                    $q->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })
                ->whereDate('payment_date', '>=', Carbon::now()->startOfYear())
                ->select('supplier_id', DB::raw('COUNT(*) as count'), DB::raw('SUM(total_amount) as total'))
                ->groupBy('supplier_id')
                ->get();

            // Calcular facturas vencidas
            $overdueInvoices = Invoice::where(function ($q) {
                    $q->whereNull('status_payment')
                        ->orWhere('status_payment', '!=', 1);
                })
                ->whereDate('payment_date', '>=', Carbon::now()->startOfYear())
                ->where(function ($q) {
                    $q->whereDate('payment_date', '<', Carbon::now())
                        ->orWhereDate('exp_date', '<', Carbon::now());
                })
                ->count();

            // Calcular totales por moneda para el frontend
            $totalsByCurrency = [
                'bs' => ['amount' => 0, 'count' => 0, 'total_usd' => 0],
                'usd' => ['amount' => 0, 'count' => 0, 'total_usd' => 0],
                'cop' => ['amount' => 0, 'count' => 0, 'total_usd' => 0],
                'usd_converted' => 0
            ];

            foreach ($invoices as $invoice) {
                $currency = strtolower($invoice->currency);
                if (isset($totalsByCurrency[$currency])) {
                    $totalsByCurrency[$currency]['amount'] += $invoice->total_amount;
                    $totalsByCurrency[$currency]['count']++;
                    $totalsByCurrency[$currency]['total_usd'] += $invoice->total_usd;
                }
                $totalsByCurrency['usd_converted'] += $invoice->total_usd;
            }

            return ApiResponse::success([
                'total_pending_invoices' => $totalPending,
                'total_amount_pending' => $totalAmount,
                'overdue_invoices' => $overdueInvoices,
                'by_currency' => $byCurrency,
                'by_supplier' => $bySupplier,
                'totals_by_currency' => $totalsByCurrency
            ], 'Estadísticas obtenidas exitosamente');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al obtener estadísticas: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Subir comprobante de pago
     */
    public function uploadReceipt(UploadReceiptRequest $request, \App\Contracts\ReceiptOcrServiceInterface $ocrService): JsonResponse
    {
        try {
            $file = $request->file('file');
            $filename = 'payment_receipt_' . time() . '.' . $file->getClientOriginalExtension();
            $path = $file->storeAs('payment_receipts', $filename, 'public');

            // Extraer automáticamente el número de referencia bancario del comprobante
            $extractedReference = $ocrService->extractReference($file);

            return ApiResponse::success([
                'url' => Storage::url($path),
                'filename' => $filename,
                'extracted_reference' => $extractedReference,
            ], 'Comprobante subido exitosamente');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al subir el comprobante: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Determinar estado de pago basado en el monto pagado
     */
    private function determinePaymentStatus($invoiceIds, $currentPaymentUSD, $totalAmountUSD): string
    {
        // Obtener el total pagado anteriormente en USD para estas facturas
        // (excluyendo el pago actual que aún no se ha registrado)
        $payments = InvoicePayment::whereHas('invoices', function ($query) use ($invoiceIds) {
            $query->whereIn('id', $invoiceIds);
        })->get();

        $previousPaymentsUSD = 0;
        foreach ($payments as $payment) {
            if ($payment->payment_method === 'USD') {
                $previousPaymentsUSD += $payment->amount;
            } else {
                // Para otras monedas, obtener la tasa de cambio y convertir a USD
                $exchangeRate = ExchangeRate::where('currency_code', $payment->payment_method)->first();
                if ($exchangeRate) {
                    $previousPaymentsUSD += round($payment->amount / $exchangeRate->rate, 2);
                }
            }
        }

        // Calcular el total pagado incluyendo el pago actual
        $totalPaidUSD = $previousPaymentsUSD + $currentPaymentUSD;


        if ($totalPaidUSD >= $totalAmountUSD) {
            return 'paid';
        } else {
            return 'partial';
        }
    }

    /**
     * Determinar estado de pago considerando solo pagos anteriores (excluyendo el actual)
     * CORRECCIÓN: Garantizar que pagos parciales NUNCA marquen como pagada
     */
    private function determinePaymentStatusCorrected($invoiceIds, $currentPaymentUSD, $totalAmountUSD): int
    {
        // CORRECCIÓN CRÍTICA: Obtener solo pagos anteriores (excluyendo el actual)
        // Usar created_at < now() - 1 segundo para excluir el pago que se está procesando
        $payments = InvoicePayment::whereHas('invoices', function ($query) use ($invoiceIds) {
            $query->whereIn('id', $invoiceIds);
        })
            ->where('created_at', '<', now()->subSecond())
            ->get();

        $previousPaymentsUSD = 0;
        foreach ($payments as $payment) {
            if ($payment->payment_method === 'USD') {
                $previousPaymentsUSD += $payment->amount;
            } else {
                // Para otras monedas, obtener la tasa de cambio y convertir a USD
                $exchangeRate = ExchangeRate::where('currency_code', $payment->payment_method)->first();
                if ($exchangeRate) {
                    $previousPaymentsUSD += round($payment->amount / $exchangeRate->rate, 2);
                }
            }
        }

        // Calcular el total pagado incluyendo el pago actual
        $totalPaidUSD = $previousPaymentsUSD + $currentPaymentUSD;

        // CORRECCIÓN CRÍTICA: Usar tolerancia muy pequeña para evitar problemas de redondeo
        // Solo marcar como pagada si el monto pagado es MAYOR que el total (con tolerancia mínima)
        $tolerance = 0.01; // 1 centavo de tolerancia para diferencias de redondeo

        if ($totalPaidUSD >= ($totalAmountUSD - $tolerance)) {
            return 1; // paid - La factura queda completamente pagada
        } else {
            return 0; // pending - La factura aún tiene saldo pendiente
        }
    }

    /**
     * Crear registro en expenses sumando los montos de todas las facturas involucradas
     */
    /**
     * Crear registro en expenses
     */
    /**
     * Crear registro en expenses
     */
    /**
     * Crear registro en expenses
     */
    private function createExpense($invoices, $payment, $iva): void
    {
        // Crear o obtener categoría
        $category = ExpenseCategory::firstOrCreate([
            'name' => 'Pagos de Facturas'
        ]);

        $invoice = $invoices->first();

        // === MAPEO DE MÉTODO DE PAGO (copiado de mapPaymentMethodToCount) ===
        $mapping = [
            'CASH' => 'Efectivo',
            'CARD' => 'Tarjeta',
            'MOBILE' => 'Pago Móvil',
            'TRANSFER' => 'Transferencia',
            'BINANCE' => 'Binance',
            'PAYPAL' => 'PayPal',
            'CREDIT' => 'Crédito',
        ];
        $countValue = $mapping[$payment->method] ?? null;
        // ===============================================================

        // ====== CONVERSION RATE - USAR LA MISMA LÓGICA QUE EN calculateUSD ======
        $conversionRate = null;

        if ($payment->payment_method === 'USD') {
            // Para USD, la tasa de conversión es 1
            $conversionRate = 1.0000;
        } else {
            // Mapear moneda para buscar en exchange_rates
            $currencyCode = $payment->payment_method === 'Bs' ? 'BS' : $payment->payment_method;

            $exchangeRate = ExchangeRate::where('currency_code', $currencyCode)->first();

            if ($exchangeRate) {
                $conversionRate = (float) $exchangeRate->rate;
            } else {
                // Si no se encuentra la tasa, dejamos null
                \Log::warning("Tasa de cambio no encontrada para: {$payment->payment_method}");
            }
        }
        // =======================================================================

        // Calcular total_usd usando la misma lógica que en calculateUSD
        $totalUSD = $payment->amount;
        if ($payment->payment_method === 'USD') {
            $totalUSD = (float) $payment->amount;
        } elseif ($conversionRate && $conversionRate > 0) {
            $totalUSD = round((float) $payment->amount / (float) $conversionRate, 2);
        }



        $exchangeRate = $invoice->is_indexed ? $conversionRate : ($invoice->currency === 'USD' ? 1.0000 : $invoice->exchange_rate);
        $exemptAmount = $invoice->is_indexed ? ($invoice->exempt_amount / $invoice->exchange_rate) * $exchangeRate ?? 0 : ($invoice->exempt_amount ?? 0);
        $taxableBase = $invoice->is_indexed ? ($invoice->taxable_base / $invoice->exchange_rate) * $exchangeRate ?? 0 : ($invoice->taxable_base ?? 0);
        $taxAmount = $invoice->is_indexed ? ($invoice->tax_amount / $invoice->exchange_rate) * $exchangeRate ?? 0 : ($invoice->tax_amount ?? 0);

        $actualAmount = (!empty($payment->source_amount) && $payment->source_amount > 0) ? (float)$payment->source_amount : (float)$payment->amount;
        $actualCurrency = !empty($payment->source_currency) ? $payment->source_currency : ($payment->payment_method ?? 'USD');

        // Crear expense: solo se aprueba automáticamente si lo realiza un administrador
        $user = auth()->user() ?? \App\Models\User::find($payment->payment_by);
        $isAdmin = $user && ($user->role_id === 1 || in_array(strtolower((string) $user->role?->name), ['admin', 'administrador']));

        Expense::create([
            'name' => "Pago Factura # {$invoice->invoice_number} - Proveedor: {$invoice->supplier->name}",
            'category_id' => $category->id,
            'amount' => $actualAmount,
            'conversion_rate' => $conversionRate, // <-- ESTE ES EL CAMPO IMPORTANTE
            'currency' => $actualCurrency,
            'expense_date' => $payment->payment_date,
            'user_id' => $user?->id ?? $payment->payment_by ?? 1,
            'has_invoice' => true,
            'is_deductible' => true,
            'tax_amount' => $taxAmount,
            'total_usd' => $totalUSD,
            'invoice_number' => $invoice->invoice_number,
            'invoice_date' => $invoice->created_invoice_date,
            'control_number' => $invoice->control_number,
            'type_of_expense' => 'Normal',
            'count' => $countValue,
            'url_file' => $payment->photo_url,
            'file_name' => $payment->photo_url ? basename($payment->photo_url) : null,
            'status' => $isAdmin ? Expense::STATUS_APPROVED : Expense::STATUS_PENDING,
            'approved_by_id' => $isAdmin ? ($user?->id ?? 1) : null,
            'approved_at' => $isAdmin ? now() : null,
        ]);
    }
    /**
     * Obtener monto ya pagado de facturas específicas
     */
    public function getPaidAmount(GetPaidAmountRequest $request): JsonResponse
    {
        try {
            $invoiceIds = $request->invoice_ids;

            // Obtener el total ya pagado en USD para estas facturas
            $payments = InvoicePayment::whereHas('invoices', function ($query) use ($invoiceIds) {
                $query->whereIn('id', $invoiceIds);
            })->get();

            $totalPaidUSD = 0;
            foreach ($payments as $payment) {
                if ($payment->payment_method === 'USD') {
                    $totalPaidUSD += $payment->amount;
                } else {
                    // Para otras monedas, obtener la tasa de cambio y convertir a USD
                    $exchangeRate = ExchangeRate::where('currency_code', $payment->payment_method)->first();
                    if ($exchangeRate) {
                        $totalPaidUSD += round($payment->amount / $exchangeRate->rate, 2);
                    }
                }
            }

            // Obtener el total de las facturas en USD usando cálculo dinámico
            $invoices = Invoice::whereIn('id', $invoiceIds)->get();
            $totalInvoiceUSD = 0;
            foreach ($invoices as $invoice) {
                $totalInvoiceUSD += $this->calculateUSD($invoice->total_amount, $invoice->currency);
            }

            // Calcular monto restante
            $remainingAmount = max(0, $totalInvoiceUSD - $totalPaidUSD);

            // Determinar si hay pagos previos
            $hasPreviousPayments = $totalPaidUSD > 0;

            // Determinar el estado de pago
            $paymentStatus = 'unpaid';
            if ($totalPaidUSD >= $totalInvoiceUSD) {
                $paymentStatus = 'paid';
            } elseif ($totalPaidUSD > 0) {
                $paymentStatus = 'partial';
            }

            return ApiResponse::success([
                'total_invoice_usd' => $totalInvoiceUSD,
                'total_paid_usd' => $totalPaidUSD,
                'remaining_amount' => $remainingAmount,
                'has_previous_payments' => $hasPreviousPayments,
                'payment_status' => $paymentStatus,
                'payment_percentage' => $totalInvoiceUSD > 0 ? round(($totalPaidUSD / $totalInvoiceUSD) * 100, 2) : 0
            ], 'Información de pagos obtenida exitosamente');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al obtener información de pagos: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Obtener proveedores para el filtro del módulo Por Pagar
     */
    public function getSuppliers(Request $request, \App\Services\PendingPayments\PendingPaymentsService $service): JsonResponse
    {
        try {
            $onlyWithPending = filter_var($request->query('only_with_pending', false), FILTER_VALIDATE_BOOLEAN);
            $suppliers = $service->getSuppliersForFilter($onlyWithPending);

            return response()->json([
                'success' => true,
                'data' => $suppliers
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error al cargar proveedores',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Normalizar códigos de moneda para consistencia
     */
    private function normalizeCurrencyCode(string $currency): string
    {
        $normalized = strtoupper(trim($currency));

        $currencyMap = [
            'BS' => 'BS',
            'Bs' => 'BS',
            'VES' => 'BS',
            'USD' => 'USD',
            'COP' => 'COP',
        ];

        return $currencyMap[$normalized] ?? $normalized;
    }

    /**
     * ISSUE #4: Determinar la moneda preferida del proveedor
     */
    private function getSupplierPreferredCurrency($supplier): string
    {
        if (!$supplier) {
            return 'USD';
        }

        $supplierName = strtolower($supplier->name);

        // Cristalmedicals siempre es USD
        if (strpos($supplierName, 'cristalmedicals') !== false) {
            return 'USD';
        }

        // Para otros proveedores, determinar por las facturas pendientes
        $invoices = Invoice::where('supplier_id', $supplier->id)
            ->whereIn('status', ['pending', 'loaded', 'to_order'])
            ->where(function ($q) {
                $q->whereNull('status_payment')
                    ->orWhere('status_payment', '!=', 1);
            })
            ->get();

        if ($invoices->isEmpty()) {
            return 'USD'; // Default
        }

        // Contar facturas por moneda
        $currencyCounts = $invoices->groupBy('currency')->map->count();

        // Retornar la moneda más común
        return $currencyCounts->sortDesc()->keys()->first() ?? 'USD';
    }

    /**
     * ISSUE #4: Calcular total en moneda del proveedor considerando facturas indexadas
     */
    private function calculateTotalInSupplierCurrency($invoices, $supplierCurrency): float
    {
        $totalUSD = 0;

        foreach ($invoices as $invoice) {
            // Para facturas indexadas en Bs, usar el monto indexado
            if ($invoice->is_indexed && $invoice->currency === 'Bs') {
                $bcvRate = ExchangeRate::where('currency_code', 'BS')->first();
                if ($bcvRate) {
                    $indexedAmountBs = round($invoice->total_usd * $bcvRate->rate, 2);
                    // Convertir a USD para el cálculo total
                    $totalUSD += $invoice->total_usd; // USD fijo para facturas indexadas
                } else {
                    $totalUSD += $invoice->total_usd;
                }
            } else {
                // Para facturas no indexadas, usar el total_usd normal
                $totalUSD += $invoice->total_usd;
            }
        }

        // Si la moneda del proveedor es USD, retornar directamente
        if ($supplierCurrency === 'USD') {
            return round($totalUSD, 2);
        }

        // Convertir desde USD a la moneda del proveedor
        $currencyCode = $supplierCurrency === 'Bs' ? 'BS' : $supplierCurrency;
        $exchangeRate = ExchangeRate::where('currency_code', $currencyCode)->first();

        if (!$exchangeRate) {
            return round($totalUSD, 2); // Fallback a USD
        }

        return round($totalUSD * $exchangeRate->rate, 2);
    }
    public function getCreditoFiscal(GetCreditoFiscalRequest $request): JsonResponse
    {
        try {
            $startDate = $request->start_date ?? now()->startOfMonth()->format('Y-m-d');
            $endDate = $request->end_date ?? now()->endOfMonth()->format('Y-m-d');

            // CRÉDITO FISCAL: Gastos con IVA (manuales, no de facturas pagadas)
            $expensesWithIva = Expense::where('tax_amount', '>', 0)
                ->where('has_invoice', false)
                ->whereBetween('expense_date', [$startDate, $endDate])
                ->get();

            // CRÉDITO FISCAL: Facturas de proveedores con IVA
            $invoicesWithIva = Invoice::with('supplier')
                ->where('tax_amount', '>', 0)
                ->whereBetween('created_invoice_date', [$startDate, $endDate])
                ->get();

            $creditoFiscal = 0;
            $totalAmount = 0;

            foreach ($expensesWithIva as $expense) {
                if ($expense->tax_amount > 0) {
                    $creditoFiscal += $expense->tax_amount;
                } elseif ($expense->currency === 'BS' || $expense->currency === 'VES') {
                    $creditoFiscal += $expense->amount * 0.16;
                }
                $totalAmount += $expense->amount;
            }

            $bcvRate = ExchangeRate::where('currency_code', 'BS')->first();
            $currentBcvRate = $bcvRate ? $bcvRate->rate : 1;

            foreach ($invoicesWithIva as $invoice) {
                if ($invoice->is_indexed && $invoice->currency === 'Bs') {
                    $creditoFiscal += ($invoice->tax_amount / $invoice->exchange_rate) * $currentBcvRate;
                    $totalAmount += ($invoice->total_amount / $invoice->exchange_rate) * $currentBcvRate;
                } else {
                    $creditoFiscal += $invoice->tax_amount;
                    $totalAmount += $invoice->total_amount;
                }
            }

            // RETENCIONES: 75% del crédito fiscal total
            $retencionesAmount = $creditoFiscal * 0.75;

            return ApiResponse::success([
                'periodo' => [
                    'start_date' => $startDate,
                    'end_date'   => $endDate
                ],
                'credito_fiscal'    => round($creditoFiscal, 2),
                'retenciones'       => round($retencionesAmount, 2),
                'detalle_credito' => [
                    'total_expenses_with_iva'  => $expensesWithIva->count() + $invoicesWithIva->count(),
                    'total_amount_expenses'    => round($totalAmount, 2),
                    'iva_calculated'           => round($creditoFiscal, 2),
                ]
            ], 'Crédito fiscal obtenido exitosamente');
        } catch (\Exception $e) {
            Log::error('Error al calcular crédito fiscal: ' . $e->getMessage());
            return ApiResponse::error('Error al calcular crédito fiscal: ' . $e->getMessage(), 500);
        }
    }

    public function getExpensesHistory(GetExpensesHistoryRequest $request): JsonResponse
    {
        try {
            $startDate = $request->start_date ?? now()->startOfMonth()->format('Y-m-d');
            $endDate = $request->end_date ?? now()->endOfMonth()->format('Y-m-d');
            $page = $request->page ?? 1;
            $itemsPerPage = $request->itemsPerPage ?? 10;

            // Gastos manuales con IVA
            $expensesQuery = Expense::with(['category'])
                ->where('tax_amount', '>', 0)
                ->where('has_invoice', false)
                ->whereBetween('expense_date', [$startDate, $endDate])
                ->get();

            // Facturas de proveedores
            $invoicesQuery = Invoice::with(['supplier'])
                ->where('tax_amount', '>', 0)
                ->whereBetween('created_invoice_date', [$startDate, $endDate])
                ->get();

            $formattedExpenses = $expensesQuery->map(function ($expense) {
                $ivaAmount = $expense->tax_amount > 0 ? $expense->tax_amount : (($expense->currency === 'BS' || $expense->currency === 'VES') ? $expense->amount * 0.16 : 0);
                $amountBs = ($expense->currency === 'BS' || $expense->currency === 'VES') ? $expense->amount : 0;

                return [
                    'id' => 'E' . $expense->id,
                    'original_id' => $expense->id,
                    'type' => 'expense',
                    'name' => $expense->name,
                    'category_name' => $expense->category->name ?? 'Gastos Manuales',
                    'amount_bs' => (float) $amountBs,
                    'amount_usd' => (float) $expense->total_usd,
                    'currency' => $expense->currency,
                    'expense_date' => $expense->expense_date,
                    'is_deductible' => (bool) $expense->is_deductible,
                    'has_invoice' => (bool) $expense->has_invoice,
                    'iva_amount' => round($ivaAmount, 2),
                    'exempt_amount' => (float) ($expense->exempt_amount ?? 0),
                    'taxable_base' => (float) ($expense->taxable_base ?? ($amountBs - round($ivaAmount, 2) - (float) ($expense->exempt_amount ?? 0))),
                    'supplier_name' => $expense->supplier_name ?? $expense->name,
                    'supplier_rif' => $expense->supplier_rif ?? null,
                    'supplier_business_name' => $expense->supplier_business_name ?? $expense->name,
                    'invoice_number' => $expense->invoice_number ?? 'N/A',
                    'created_at' => $expense->created_at,
                    'updated_at' => $expense->updated_at,
                    'sort_date' => $expense->expense_date,
                ];
            });

            $bcvRate = ExchangeRate::where('currency_code', 'BS')->first();
            $currentBcvRate = $bcvRate ? $bcvRate->rate : 1;

            $formattedInvoices = $invoicesQuery->map(function ($invoice) use ($currentBcvRate) {
                if ($invoice->is_indexed && $invoice->currency === 'Bs') {
                    $ivaAmountBs = ($invoice->tax_amount / $invoice->exchange_rate) * $currentBcvRate;
                    $amountBs = ($invoice->total_amount / $invoice->exchange_rate) * $currentBcvRate;
                    $exemptAmountBs = ($invoice->exempt_amount / $invoice->exchange_rate) * $currentBcvRate;
                } else {
                    $ivaAmountBs = $invoice->currency === 'Bs' ? $invoice->tax_amount : 0;
                    $amountBs = $invoice->currency === 'Bs' ? $invoice->total_amount : 0;
                    $exemptAmountBs = $invoice->currency === 'Bs' ? $invoice->exempt_amount : 0;
                }

                $supplier = $invoice->supplier;

                return [
                    'id' => 'I' . $invoice->id,
                    'original_id' => $invoice->id,
                    'type' => 'invoice',
                    'name' => "Factura Proveedor #{$invoice->invoice_number}",
                    'category_name' => 'Facturas de Proveedores',
                    'amount_bs' => (float) $amountBs,
                    'amount_usd' => (float) $invoice->total_usd,
                    'currency' => $invoice->currency,
                    'expense_date' => $invoice->created_invoice_date,
                    'is_deductible' => true,
                    'has_invoice' => true,
                    'iva_amount' => round($ivaAmountBs, 2),
                    'exempt_amount' => (float) $exemptAmountBs,
                    'taxable_base' => (float) ($invoice->taxable_base ?? ($amountBs - round($ivaAmountBs, 2) - $exemptAmountBs)),
                    'supplier_name' => $supplier ? $supplier->name : 'N/A',
                    'supplier_rif' => $supplier ? $supplier->rif : 'N/A',
                    'supplier_business_name' => $supplier ? $supplier->business_name : 'N/A',
                    'invoice_number' => $invoice->invoice_number,
                    'created_at' => $invoice->created_at,
                    'updated_at' => $invoice->updated_at,
                    'sort_date' => $invoice->created_invoice_date,
                ];
            });

            $allRecords = $formattedExpenses->concat($formattedInvoices)->sortByDesc(function ($item) {
                return $item['sort_date'] . '_' . $item['id'];
            })->values();

            $totalRecords = $allRecords->count();
            $offset = ($page - 1) * $itemsPerPage;
            $itemsForPage = $allRecords->slice($offset, $itemsPerPage)->values();

            $pageTotals = [
                'total_amount' => $itemsForPage->sum('amount_bs'),
                'total_iva' => $itemsForPage->sum('iva_amount'),
                'total_expenses' => $itemsForPage->count()
            ];

            return ApiResponse::success([
                'data' => $itemsForPage->toArray(),
                'pagination' => [
                    'current_page' => $page,
                    'per_page' => $itemsPerPage,
                    'total' => $totalRecords,
                    'last_page' => ceil($totalRecords / $itemsPerPage),
                    'from' => $totalRecords > 0 ? $offset + 1 : 0,
                    'to' => min($offset + $itemsPerPage, $totalRecords)
                ],
                'totals' => $pageTotals,
                'periodo' => [
                    'start_date' => $startDate,
                    'end_date' => $endDate
                ]
            ], 'Registros de crédito fiscal combinados exitosamente');
        } catch (\Exception $e) {
            Log::error('Error al obtener registros de gastos: ' . $e->getMessage());
            return ApiResponse::error('Error al obtener registros de gastos: ' . $e->getMessage(), 500);
        }
    }

    /**
     * ISSUE #3: Calcular monto indexado para facturas indexadas
     * Para facturas indexadas: Bs = USD × Tasa BCV actual
     */
    private function calculateIndexedAmount($invoice): array
    {
        if (!$invoice->is_indexed || $invoice->currency !== 'Bs') {
            return [
                'original_amount' => $invoice->total_amount,
                'original_amount_usd' => $invoice->total_usd,
                'is_indexed' => false
            ];
        }

        // Obtener tasa BCV actual (BS)
        $exchangeRate = ExchangeRate::where('currency_code', 'BS')->first();
        if (!$exchangeRate) {
            // Si no hay tasa BCV, usar la tasa original de la factura
            return [
                'original_amount' => $invoice->total_amount,
                'original_amount_usd' => $invoice->total_usd,
                'is_indexed' => false
            ];
        }

        // Calcular monto indexado: USD × Tasa BCV actual
        $indexedAmountBs = round($invoice->total_usd * $exchangeRate->rate, 2);

        return [
            'original_amount' => $invoice->total_amount,
            'original_amount_usd' => $invoice->total_usd,
            'indexed_amount' => $indexedAmountBs,
            'indexed_amount_usd' => $invoice->total_usd, // El USD sigue siendo el mismo
            'is_indexed' => true,
            'bcv_rate' => $exchangeRate->rate,
            'rate_date' => $exchangeRate->updated_at
        ];
    }

    /**
     * ISSUE #3: Cambiar estado de indexación de una factura
     */
    public function toggleIndexedStatus(Request $request, $invoiceId): JsonResponse
    {
        try {
            $invoice = Invoice::find($invoiceId);
            if (!$invoice && $request->filled('invoice_number')) {
                $rawNum = (string) $request->input('invoice_number');
                $cleanNum = ltrim(preg_replace('/\D/', '', $rawNum) ?: $rawNum, '0');
                $invoice = Invoice::where('invoice_number', $rawNum)
                    ->orWhere('invoice_number', 'LIKE', "%{$cleanNum}")
                    ->first();
            }

            if (!$invoice) {
                return ApiResponse::error("No se encontró la factura #{$invoiceId} en el sistema.", 404);
            }

            $isIndexed = $request->boolean('is_indexed');

            $invoice->update(['is_indexed' => $isIndexed]);

            return ApiResponse::success([
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'is_indexed' => $invoice->is_indexed,
                'message' => $isIndexed ? 'Factura marcada como indexada' : 'Factura desmarcada como indexada'
            ]);
        } catch (\Exception $e) {
            return ApiResponse::error('Error al actualizar el estado de indexación: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Actualizar la fecha de pago de una factura
     */
    public function updatePaymentDate(UpdatePaymentDateRequest $request, $invoiceId): JsonResponse
    {
        try {
            $invoice = Invoice::find($invoiceId);
            if (!$invoice && $request->filled('invoice_number')) {
                $rawNum = (string) $request->input('invoice_number');
                $cleanNum = ltrim(preg_replace('/\D/', '', $rawNum) ?: $rawNum, '0');
                $invoice = Invoice::where('invoice_number', $rawNum)
                    ->orWhere('invoice_number', 'LIKE', "%{$cleanNum}")
                    ->first();
            }

            if (!$invoice) {
                return ApiResponse::error("No se encontró la factura #{$invoiceId} en el sistema.", 404);
            }

            $newPaymentDate = $request->payment_date;
            $isOverdue = $newPaymentDate ? Carbon::parse($newPaymentDate)->startOfDay()->lt(Carbon::today()) : false;

            $updateData = [
                'payment_date' => $newPaymentDate,
            ];

            if ($isOverdue) {
                $updateData['is_indexed'] = true;
            }

            $invoice->update($updateData);

            return ApiResponse::success($invoice, 'Fecha de pago actualizada exitosamente');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al actualizar la fecha: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Marcar una factura como pagada directamente (sin generar gastos)
     */
    public function markAsPaidDirectly(Request $request, $invoiceId): JsonResponse
    {
        try {
            $invoice = Invoice::find($invoiceId);
            
            if (!$invoice && $request->filled('invoice_number')) {
                $rawNum = (string) $request->input('invoice_number');
                $cleanNum = ltrim(preg_replace('/\D/', '', $rawNum) ?: $rawNum, '0');
                $invoice = Invoice::where('invoice_number', $rawNum)
                    ->orWhere('invoice_number', 'LIKE', "%{$cleanNum}")
                    ->first();
            }

            if (!$invoice) {
                return ApiResponse::error("No se encontró la factura #{$invoiceId} en el sistema. Es posible que haya sido actualizada o sincronizada recientemente.", 404);
            }

            $invoice->update([
                'status_payment' => 1,
                'status' => 'ordered',
                'payment_date' => $invoice->payment_date ?: now()->toDateString(),
            ]);

            return ApiResponse::success($invoice, 'Factura marcada como pagada (sin registro de gasto)');
        } catch (\Exception $e) {
            return ApiResponse::error('Error al marcar factura como pagada: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Marcar un conjunto de facturas como pagadas en lote (sin generar gastos)
     */
    public function bulkMarkAsPaid(BulkUpdateInvoiceStatusRequest $request): JsonResponse
    {
        try {
            $invoiceIds = $request->validated('invoice_ids', []);
            $invoiceNumbers = $request->validated('invoice_numbers', []);

            $query = Invoice::query();
            if (!empty($invoiceIds) && is_array($invoiceIds)) {
                $query->whereIn('id', $invoiceIds);
            }
            if (!empty($invoiceNumbers) && is_array($invoiceNumbers)) {
                $query->orWhereIn('invoice_number', $invoiceNumbers);
            }

            $updated = $query->update([
                'status_payment' => 1,
                'status' => 'ordered',
                'payment_date' => now()->toDateString(),
            ]);

            return ApiResponse::success([
                'updated_count' => $updated,
                'invoice_ids' => $invoiceIds,
            ], "{$updated} facturas marcadas como pagadas exitosamente.");
        } catch (\Exception $e) {
            return ApiResponse::error('Error al marcar facturas como pagadas: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Marcar un conjunto de facturas como pendientes (status_payment = 0) en lote
     */
    public function bulkMarkAsPending(BulkUpdateInvoiceStatusRequest $request): JsonResponse
    {
        try {
            $invoiceIds = $request->validated('invoice_ids', []);
            $invoiceNumbers = $request->validated('invoice_numbers', []);

            $query = Invoice::query();
            if (!empty($invoiceIds) && is_array($invoiceIds)) {
                $query->whereIn('id', $invoiceIds);
            }
            if (!empty($invoiceNumbers) && is_array($invoiceNumbers)) {
                $query->orWhereIn('invoice_number', $invoiceNumbers);
            }

            $updated = $query->update([
                'status_payment' => 0,
                'status' => 'pending',
            ]);

            return ApiResponse::success([
                'updated_count' => $updated,
                'invoice_ids' => $invoiceIds,
            ], "{$updated} facturas marcadas como pendientes (por pagar) exitosamente.");
        } catch (\Exception $e) {
            return ApiResponse::error('Error al marcar facturas como pendientes: ' . $e->getMessage(), 500);
        }
    }


    /**
     * Calcular monto restante para una factura individual considerando pagos parciales
     */
    private function calculateRemainingAmountForInvoice(Invoice $invoice): float
    {
        // Obtener todos los pagos para esta factura
        $payments = InvoicePayment::whereHas('invoices', function ($query) use ($invoice) {
            $query->where('id', $invoice->id);
        })->get();

        $totalPaidUSD = 0;
        foreach ($payments as $payment) {
            if ($payment->payment_method === 'USD') {
                $totalPaidUSD += $payment->amount;
            } else {
                $rateCurrency = ($payment->payment_method === 'COP') ? 'COPC' : $payment->payment_method;
                $exchangeRate = ExchangeRate::where('currency_code', $rateCurrency)->first();
                if ($exchangeRate) {
                    $totalPaidUSD += round($payment->amount / $exchangeRate->rate, 2);
                }
            }
        }

        // Calcular monto restante en USD
        $remainingAmountUSD = max(0, $invoice->total_usd - $totalPaidUSD);

        // Convertir a moneda original de la factura
        if ($invoice->currency === 'Bs') {
            $exchangeRate = ExchangeRate::where('currency_code', 'BS')->first();
            if ($exchangeRate) {
                return round($remainingAmountUSD * $exchangeRate->rate, 2);
            }
        } elseif ($invoice->currency === 'COP') {
            $exchangeRate = ExchangeRate::where('currency_code', 'COP')->first();
            if ($exchangeRate) {
                return round($remainingAmountUSD * $exchangeRate->rate, 2);
            }
        }

        return $remainingAmountUSD; // Para USD
    }

    /**
     * Calcular monto restante USD para una factura individual considerando pagos parciales
     */
    private function calculateRemainingAmountUSDForInvoice(Invoice $invoice): float
    {
        // Obtener todos los pagos para esta factura
        $payments = InvoicePayment::whereHas('invoices', function ($query) use ($invoice) {
            $query->where('id', $invoice->id);
        })->get();

        $totalPaidUSD = 0;
        foreach ($payments as $payment) {
            if ($payment->payment_method === 'USD') {
                $totalPaidUSD += $payment->amount;
            } else {
                $rateCurrency = ($payment->payment_method === 'COP') ? 'COPC' : $payment->payment_method;
                $exchangeRate = ExchangeRate::where('currency_code', $rateCurrency)->first();
                if ($exchangeRate) {
                    $totalPaidUSD += round($payment->amount / $exchangeRate->rate, 2);
                }
            }
        }

        // Retornar monto restante en USD
        return max(0, $invoice->total_usd - $totalPaidUSD);
    }
}
