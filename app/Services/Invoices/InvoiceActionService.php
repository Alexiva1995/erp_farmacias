<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Models\AutoOrder;
use App\Models\AutoOrderDetail;
use App\Models\DiscountRule;
use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\InvoiceReturn;
use App\Models\PaymentRule;
use App\Models\ProductLot;
use App\Models\SupplierDiscount;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class InvoiceActionService
{
    public function createInvoice(array $data): Invoice
    {
        return DB::transaction(function () use ($data) {
            $totalUSD = $this->calculateTotalUSD($data);
            $autoOrder = AutoOrder::where('supplier_id', $data['supplier_id'])
                ->whereIn('status', [0, 1])
                ->orderBy('status', 'desc') // Priorizar las que ya están ENVIADAS (1) sobre las PENDIENTES (0)
                ->orderByDesc('created_at')
                ->select(['id'])
                ->first();

            $isExpense = !empty($data['is_expense']);
            $hasIslr = $isExpense && !empty($data['has_islr_retention']);
            $isFiscal = isset($data['is_fiscal']) ? (bool) $data['is_fiscal'] : true;

            $invoiceData = [
                'auto_order_id' => $autoOrder->id ?? null,
                'supplier_id' => $data['supplier_id'],
                'invoice_number' => $data['invoice_number'],
                'control_number' => $data['control_number'],
                'exp_date' => $data['exp_date'],
                'payment_date' => $data['payment_date'] ?? null,
                'received_date' => $data['received_date'],
                'created_invoice_date' => $data['created_invoice_date'],
                'exempt_amount' => $data['exempt_amount'] ?? 0,
                'taxable_base' => $data['taxable_base'] ?? 0,
                'tax_amount' => $data['tax_amount'] ?? 0,
                'exchange_rate' => $data['currency'] === 'USD' ? 1 : $data['exchange_rate'],
                'total_amount' => $data['total_amount'],
                'total_usd' => $totalUSD,
                'currency' => $data['currency'],
                'discount_rule_id' => $data['discount_rule_id'] ?? null,
                'status' => $isExpense ? 'ordered' : 'pending',
                'ordered_by' => $isExpense ? (Auth::id() ?? $data['registered_by'] ?? null) : null,
                'registered_by' => Auth::id() ?? $data['registered_by'] ?? null,
                'uploaded_by' => Auth::id() ?? $data['uploaded_by'] ?? null,
                'status_payment' => 0,
            ];

            // Blindaje de columnas si el tenant no ha corrido la última migración
            if (\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'is_expense')) {
                $invoiceData['is_expense'] = $isExpense;
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'has_islr_retention')) {
                $invoiceData['has_islr_retention'] = $hasIslr;
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('invoices', 'is_fiscal')) {
                $invoiceData['is_fiscal'] = $isFiscal;
            }

            return Invoice::create($invoiceData);
        });
    }

    public function deleteInvoice(Invoice $invoice): void
    {
        if ($invoice->payments()->exists()) {
            throw new Exception("No se puede eliminar una factura que ya tiene pagos registrados.");
        }

        DB::transaction(function () use ($invoice) {
            $invoice->update(['status' => 'deleted']);
        });
    }

    public function bulkDeleteInvoicesBeforeDate(string $beforeDate): int
    {
        return DB::transaction(function () use ($beforeDate) {
            return Invoice::where(function ($q) use ($beforeDate) {
                $q->whereDate('created_invoice_date', '<=', $beforeDate)
                  ->orWhere(function ($sub) use ($beforeDate) {
                      $sub->whereNull('created_invoice_date')
                          ->whereDate('created_at', '<=', $beforeDate);
                  });
            })
            ->where('status', '!=', 'deleted')
            ->whereDoesntHave('payments')
            ->update(['status' => 'deleted']);
        });
    }

    public function updateInvoiceData(Invoice $invoice, array $data): Invoice
    {
        if (!in_array($invoice->status, ['pending', 'loaded'])) {
            throw new Exception("Solo se pueden actualizar los datos de una factura en estado 'pendiente' o 'cargada'.");
        }

        return DB::transaction(function () use ($invoice, $data) {
            $totalUSD = $this->calculateTotalUSD($data);

            $invoiceData = [
                'supplier_id' => $data['supplier_id'],
                'invoice_number' => $data['invoice_number'],
                'control_number' => $data['control_number'],
                'exp_date' => $data['exp_date'],
                'payment_date' => $data['payment_date'] ?? null,
                'received_date' => $data['received_date'],
                'exempt_amount' => $data['exempt_amount'] ?? 0,
                'taxable_base' => $data['taxable_base'] ?? 0,
                'tax_amount' => $data['tax_amount'] ?? 0,
                'exchange_rate' => $data['currency'] === 'USD' ? 1 : $data['exchange_rate'],
                'total_amount' => $data['total_amount'],
                'total_usd' => $totalUSD,
                'currency' => $data['currency'],
                'discount_rule_id' => $data['discount_rule_id'] ?? null,
                'created_invoice_date' => $data['created_invoice_date'],
            ];

            if (array_key_exists('is_expense', $data) && \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'is_expense')) {
                $invoiceData['is_expense'] = (bool)$data['is_expense'];
                if ($invoiceData['is_expense']) {
                    $invoiceData['status'] = 'ordered';
                    $invoiceData['ordered_by'] = Auth::id() ?? $invoice->ordered_by;
                }
            }

            if (array_key_exists('has_islr_retention', $data) && \Illuminate\Support\Facades\Schema::hasColumn('invoices', 'has_islr_retention')) {
                $invoiceData['has_islr_retention'] = (bool)$data['has_islr_retention'];
            }

            if (Auth::check()) {
                $invoiceData['registered_by'] = Auth::id();
            }
            $invoice->update($invoiceData);

            return $invoice->fresh(['details.product', 'supplier', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);
        });
    }
    public function saveInvoiceDetails(Invoice $invoice, array $data): Invoice
    {
        if ($invoice->status !== 'pending') {
            throw new Exception("Solo se puede guardar el progreso en facturas con estado 'pendiente'.");
        }

        return DB::transaction(function () use ($invoice, $data) {
            $invoiceUpdateData = $data['invoice'] ?? [];
            if (Auth::check()) {
                $invoiceUpdateData['registered_by'] = Auth::id();
            }
            $invoice->update($invoiceUpdateData);

            $generalDiscountId = $data['invoice']['supplier_discount_id'] ?? null;
            $discountPercentage = 0;

            if ($generalDiscountId) {
                $discountRecord = DB::table('supplier_discounts')
                    ->where('id', $generalDiscountId)
                    ->first();
                if ($discountRecord) {
                    $discountPercentage = (float) $discountRecord->discount_percentage;
                }
            }

            $productIds = collect($data['details'])
                ->pluck('product.id')
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            $autoOrderDetailMapping = [];

            if (!empty($productIds) && !empty($invoice->autoOrder)) {
                $autoOrderDetails = DB::table('auto_order_details')
                    ->join('product_suppliers', 'auto_order_details.product_suppliers_id', '=', 'product_suppliers.id')
                    ->where('auto_order_details.order_id', $invoice->autoOrder->id)
                    ->whereIn('product_suppliers.product_id', $productIds)
                    ->select(
                        'auto_order_details.id',
                        'product_suppliers.product_id',
                        'auto_order_details.received'
                    )
                    ->get()
                    ->keyBy('product_id')
                    ->toArray();

                foreach ($autoOrderDetails as $detail) {
                    $autoOrderDetailMapping[$detail->product_id] = $detail;
                }
            }

            $invoice->details()->delete();
            $invoice->returns()->delete();
            $autoOrderDetailsToUpdate = [];

            $currency = $invoice->currency;
            $rate = (float) ($invoice->exchange_rate ?? 0);

            if ($currency !== 'USD' && $rate <= 0) {
                throw new Exception("La tasa de cambio para la moneda {$currency} debe ser mayor a 0.");
            }

            foreach ($data['details'] as $index => $detail) {
                if ($detail['quantity'] <= 0) {
                    Log::warning('Skipping detail with quantity <= 0', ['detail' => $detail]);
                    continue;
                }

                $productId = $detail['product']['id'];
                // Si el flujo manual envía barcode en el detalle, limpiarlo/sanearlo antes de persistir o consultar
                if (array_key_exists('barcode', $detail['product'] ?? []) || array_key_exists('barcode', $detail)) {
                    $rawManualBarcode = $detail['barcode'] ?? ($detail['product']['barcode'] ?? null);
                    $sanitizedBarcode = $this->sanitizeManualBarcode(is_string($rawManualBarcode) ? $rawManualBarcode : null);
                    if (array_key_exists('barcode', $detail)) {
                        $detail['barcode'] = $sanitizedBarcode;
                    }
                }
                $quantity = (float) $detail['quantity'];
                $unitCostInInvoiceCurrency = (float) $detail['unit_cost'];
                $taxEnabled = isset($detail['tax_enabled']) && $detail['tax_enabled'] === true;
                $displayOrder = isset($detail['display_order']) ? (int) $detail['display_order'] : $index;

                // Si se marca que tiene IVA en la factura, asegurar que se guarde como IVA en la ficha del producto
                if ($taxEnabled) {
                    $productModel = \App\Models\Product::withoutGlobalScopes()->find($productId);
                    if ($productModel && !$productModel->iva) {
                        $productModel->update(['iva' => 1]);
                    }
                }

                $autoOrderDetail = $autoOrderDetailMapping[$productId] ?? null;
                $autoOrderDetailId = $autoOrderDetail ? $autoOrderDetail->id : null;

                // $totalCostInInvoiceCurrency = $quantity * $unitCostInInvoiceCurrency;

                $subtotal = $quantity * $unitCostInInvoiceCurrency;
                $discountAmount = $subtotal * ($discountPercentage / 100);
                $totalAfterDiscount = $subtotal - $discountAmount;

                /*if ($taxEnabled) {
                    $totalCostInInvoiceCurrency = $totalAfterDiscount * 1.16;
                }*/
                $totalCostInInvoiceCurrency = $taxEnabled ? $totalAfterDiscount * 1.16 : $totalAfterDiscount;
                $totalCostInInvoiceCurrency = round($totalCostInInvoiceCurrency, 2);

                if (isset($detail['is_return']) && $detail['is_return'] === true) {
                    $refundAmount = $totalCostInInvoiceCurrency;
                    InvoiceReturn::create([
                        'invoice_id' => $invoice->id,
                        'product_id' => $productId,
                        'product_variant_id' => $detail['product_variant_id'] ?? null,
                        'quantity' => $quantity,
                        'amount_refunded' => $refundAmount,
                        'return_date' => Carbon::today(),
                        'lot_number' => $detail['lot_number'] ?? null,
                        'expiration_date' => $detail['expiration_date'] ?? null,
                        'auto_order_details_id' => $autoOrderDetailId,
                        'supplier_discount_percentage' => $discountPercentage,
                    ]);
                } else {
                    $invoice->details()->create([
                        'product_id' => $productId,
                        'product_variant_id' => $detail['product_variant_id'] ?? null,
                        'quantity' => $quantity,
                        'unit_cost' => $unitCostInInvoiceCurrency,
                        'total_cost' => $totalCostInInvoiceCurrency,
                        'lot_number' => $detail['lot_number'],
                        'expiration_date' => $detail['expiration_date'],
                        'location' => $detail['location'],
                        'tax_enabled' => $taxEnabled,
                        'auto_order_details_id' => $autoOrderDetailId,
                        'supplier_discount_percentage' => $discountPercentage,
                        'display_order' => $displayOrder,
                    ]);

                    if ($autoOrderDetailId) {
                        $autoOrderDetailsToUpdate[$autoOrderDetailId] = $autoOrderDetailId;
                    }
                }
            }

            if (!empty($autoOrderDetailsToUpdate) && !empty($invoice->autoOrder)) {
                DB::table('auto_order_details')
                    ->whereIn('id', array_values($autoOrderDetailsToUpdate))
                    ->update([
                        'received' => 1,
                        'status' => 1
                    ]);

                $allDetailsCount = DB::table('auto_order_details')
                    ->where('order_id', $invoice->autoOrder->id)
                    ->count();

                $completedDetailsCount = DB::table('auto_order_details')
                    ->where('order_id', $invoice->autoOrder->id)
                    ->where('status', 1)
                    ->count();

                if ($allDetailsCount > 0 && $allDetailsCount === $completedDetailsCount) {
                    DB::table('auto_orders')
                        ->where('id', $invoice->autoOrder->id)
                        ->update(['status' => 1]);
                }
            }

            return $invoice->fresh(['details.product', 'supplier', 'returns.product', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);
        });
    }
    public function finalizeInvoice(Invoice $invoice): Invoice
    {
        if ($invoice->status !== 'pending') {
            throw new Exception("Solo se pueden finalizar facturas en estado 'pendiente'.");
        }

        return DB::transaction(function () use ($invoice) {
            $finalizeData = [
                'status' => 'loaded',
                'loaded_by' => Auth::id() ?? $invoice->loaded_by,
            ];
            if (Auth::check()) {
                $finalizeData['registered_by'] = Auth::id();
            }
            $invoice->update($finalizeData);

            // Activar productos pendientes de aprobación (is_pending_approval = true) al finalizar la carga
            foreach ($invoice->details as $detail) {
                if ($detail->product && $detail->product->is_pending_approval) {
                    $this->activatePendingProduct($detail->product);
                }
            }

            return $invoice->fresh(['details.product', 'supplier', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);
        });
    }

    /**
     * Saca un producto de cuarentena únicamente si ya existe homologado en master_catalog.
     * Si no existe en Master, se mantiene en cuarentena (is_pending_approval = true) sin mutar el Master en silencio.
     */
    private function activatePendingProduct(\App\Models\Product $product): void
    {
        $barcode = trim((string) ($product->barcode ?? ''));
        if ($barcode === '' || !config('database.connections.master_catalog')) {
            \Illuminate\Support\Facades\Log::warning("Producto pendiente #{$product->id} permanece en cuarentena: sin barcode o sin conexión master_catalog.");
            return;
        }

        try {
            if (!\Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('products')) {
                \Illuminate\Support\Facades\Log::warning("Producto pendiente #{$product->id} permanece en cuarentena: tabla products no disponible en master_catalog.");
                return;
            }

            $masterProduct = DB::connection('master_catalog')
                ->table('products')
                ->select(['id', 'name'])
                ->where('barcode', $barcode)
                ->first();

            if (!$masterProduct) {
                \Illuminate\Support\Facades\Log::info("Producto pendiente #{$product->id} ({$barcode}) permanece en cuarentena: no existe aún en master_catalog.");
                return;
            }

            $product->update([
                'is_pending_approval' => false,
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Producto pendiente #{$product->id} ({$barcode}) permanece en cuarentena por error consultando master_catalog: " . $e->getMessage());
        }
    }

    /**
     * Limpia y sanea un código de barras recibido en carga manual de facturas.
     */
    private function sanitizeManualBarcode(?string $raw): ?string
    {
        $clean = trim((string) ($raw ?? ''));
        $clean = preg_replace('/\s+/', '', $clean) ?? '';
        if ($clean === '' || $clean === '.' || $clean === '0' || strtolower($clean) === 'null' || strtolower($clean) === 'n/a') {
            return null;
        }

        return $clean;
    }
    public function approveInvoice(Invoice $invoice, array $data): Invoice
    {
        if ($invoice->status !== 'loaded') {
            throw new Exception("Solo se pueden aprobar facturas en estado 'cargada'.");
        }

        return DB::transaction(function () use ($invoice, $data) {
            $enableInvoiceLocations = \App\Models\GeneralSetting::first()?->enable_invoice_locations ?? true;
            $finalStatus = $enableInvoiceLocations ? 'to_order' : 'ordered';

            $updateData = ['status' => $finalStatus];
            if (Auth::check()) {
                $updateData['ordered_by'] = Auth::id();
            } elseif (!$enableInvoiceLocations) {
                $updateData['ordered_by'] = Auth::id();
            }
            $paymentRule = null;

            if (!empty($data['payment_rule_id'])) {
                $paymentRule = PaymentRule::findOrFail($data['payment_rule_id']);
                $discountPercentage = $paymentRule->discount_percentage;

                $discountAmount = ($invoice->total_amount * $discountPercentage) / 100;
                $updateData['total_amount_discount'] = $invoice->total_amount - $discountAmount;
                $updateData['payment_rule_id'] = $paymentRule->id;

                foreach ($invoice->details as $detail) {
                    $originalUnitCost = $detail->unit_cost;

                    $discountAmountDetail = ($originalUnitCost * $discountPercentage) / 100;
                    $finalUnitCost = $originalUnitCost - $discountAmountDetail;

                    $detail->update([
                         'unit_cost' => $finalUnitCost,
                         'total_cost' => $finalUnitCost * $detail->quantity,
                    ]);
                }
            }

            // Activar productos pendientes de aprobación (is_pending_approval = true)
            foreach ($invoice->details as $detail) {
                if ($detail->product && $detail->product->is_pending_approval) {
                    $this->activatePendingProduct($detail->product);
                }
            }

            $invoice->update($updateData);
            $invoice->refresh();

            // Cargar detalles con productos y rentabilidad
            $invoice->load(['details.product.profitability']);

            // Crear lotes y movimientos al aprobar sincronizadamente por detalle
            // Se usa $skipMovementCreation = true para evitar movimientos automáticos redundantes de lotes,
            // ya que handleInvoiceDetailMovement gestiona el movimiento oficial de compra.
            \App\Observers\ProductLotObserver::$skipMovementCreation = true;
            try {
                foreach ($invoice->details as $detail) {
                    // Convertir unit_cost a USD antes de crear el lote
                    $unitCostInInvoiceCurrency = (float) $detail->unit_cost;
                    $rate = (float) ($invoice->exchange_rate ?? 1);
                    $unitCostInUSD = $invoice->currency === 'USD'
                        ? $unitCostInInvoiceCurrency
                        : ($rate > 0 ? $unitCostInInvoiceCurrency / $rate : $unitCostInInvoiceCurrency);

                    // Crear lote
                    $productLot = $this->createProductLot($detail, (float) $unitCostInUSD, $invoice);

                    if (!$enableInvoiceLocations) {
                        $productLot->update(['location' => 'N/A']);
                        $detail->update(['location' => 'N/A']);
                    }

                    // Registrar movimiento oficial de compra por cada renglón procesado
                    \App\Observers\ProductObserver::handleInvoiceDetailMovement($invoice, $detail, $productLot->id);
                }
            } finally {
                \App\Observers\ProductLotObserver::$skipMovementCreation = false;
            }

            return $invoice->fresh(['details.product', 'supplier', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);
        });
    }

    public function rejectInvoice(Invoice $invoice): Invoice
    {
        if ($invoice->status !== 'loaded') {
            throw new Exception("Solo se pueden rechazar facturas en estado 'cargada'.");
        }

        return DB::transaction(function () use ($invoice) {
            $invoice->update([
                'status' => 'pending'
            ]);

            return $invoice->fresh(['details.product', 'supplier', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);
        });
    }

    private function createProductLot($detail, float $finalUnitCost, Invoice $invoice): ProductLot
    {
        $enableLots = \App\Models\GeneralSetting::first()?->enable_lots ?? true;
        $hasVariantCol = \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'product_variant_id');
        $hasInvoiceCol = \Illuminate\Support\Facades\Schema::hasColumn('product_lots', 'invoice_id');
        $variantId = $detail->product_variant_id ?? null;

        if (!$enableLots) {
            $uniqueLotQuery = ProductLot::where('product_id', $detail->product_id)
                ->where('lot_number', 'LOTE-UNICO');

            if ($hasVariantCol) {
                $variantId
                    ? $uniqueLotQuery->where('product_variant_id', $variantId)
                    : $uniqueLotQuery->whereNull('product_variant_id');
            }

            $uniqueLot = $uniqueLotQuery->first();

            if ($uniqueLot) {
                $uniqueLot->update([
                    'quantity' => $uniqueLot->quantity + $detail->quantity,
                    'unit_cost' => $finalUnitCost,
                ]);
                return $uniqueLot;
            }

            $lotData = [
                'product_id' => $detail->product_id,
                'supplier_id' => $invoice->supplier_id,
                'lot_number' => 'LOTE-UNICO',
                'expiration_date' => '2050-12-31',
                'quantity' => $detail->quantity,
                'location' => 'PRINCIPAL',
                'unit_cost' => $finalUnitCost,
            ];
            if ($hasVariantCol) {
                $lotData['product_variant_id'] = $variantId;
            }
            if ($hasInvoiceCol) {
                $lotData['invoice_id'] = $invoice->id;
            }

            return ProductLot::create($lotData);
        }

        $lotNumber = !empty(trim($detail->lot_number ?? '')) ? trim($detail->lot_number) : 'S/L';

        $lotData = [
            'product_id' => $detail->product_id,
            'supplier_id' => $invoice->supplier_id,
            'lot_number' => $lotNumber,
            'expiration_date' => $detail->expiration_date,
            'quantity' => $detail->quantity,
            'location' => $detail->location ?? null,
            'unit_cost' => $finalUnitCost,
        ];
        if ($hasVariantCol) {
            $lotData['product_variant_id'] = $variantId;
        }
        if ($hasInvoiceCol) {
            $lotData['invoice_id'] = $invoice->id;
        }

        return ProductLot::create($lotData);
    }

    private function createInvoiceReturn($detail, Invoice $invoice): InvoiceReturn
    {
        $amountRefunded = $detail->quantity * $detail->unit_cost;

        return InvoiceReturn::create([
            'invoice_id' => $invoice->id,
            'product_id' => $detail->product_id,
            'quantity' => $detail->quantity,
            'amount_refunded' => $amountRefunded,
            'return_date' => Carbon::today(),
        ]);
    }

    private function calculateTotalUSD(array $data): float
    {
        $currency = $data['currency'];
        $totalAmount = $data['total_amount'];

        if ($currency === 'USD') {
            return $totalAmount;
        }

        $rate = $data['exchange_rate'] ?? 1;

        if ($rate <= 0) {
            throw new Exception("La tasa de cambio debe ser mayor a 0");
        }

        return round($totalAmount / $rate, 2);
    }

    private function convertInvoiceDataToUSD(array $data): array
    {
        $currency = $data['currency'];

        if ($currency === 'USD') {
            $data['total_usd'] = $data['total_amount'];
            return $data;
        }

        $rate = $this->getExchangeRateForCurrency($currency);

        $fieldsToConvert = [
            'exempt_amount',
            'taxable_base',
            'tax_amount',
            'total_amount'
        ];

        foreach ($fieldsToConvert as $field) {
            if (isset($data[$field])) {
                $data[$field] = round($data[$field] / $rate, 2);
            }
        }

        $data['total_usd'] = $data['total_amount'];

        return $data;
    }

    private function getExchangeRateForCurrency(string $currencyCode): float
    {
        if ($currencyCode === 'USD') {
            return 1.0;
        }

        $mappedCode = ['Bs' => 'BS'][$currencyCode] ?? $currencyCode;

        $exchangeRate = ExchangeRate::where('currency_code', $mappedCode)->first();

        if (!$exchangeRate) {
            throw new Exception("Tipo de cambio no configurado en el sistema para la moneda: {$mappedCode}");
        }

        return (float) $exchangeRate->rate;
    }
    public function updateInvoiceLocations(Invoice $invoice, array $data): Invoice
    {
        if ($invoice->status !== 'to_order') {
            throw new Exception("Solo se pueden ubicar productos en facturas con estado 'ordenada'.");
        }

        return DB::transaction(function () use ($invoice, $data) {
            foreach ($data['details'] as $detailData) {
                $detail = InvoiceDetail::find($detailData['id']);

                if ($detail && $detail->invoice_id === $invoice->id) {
                    // Actualizar ubicación en el detalle
                    $detail->update(['location' => $detailData['location']]);

                    // Actualizar ubicación en el lote correspondiente
                    // Buscar el lote por producto, número de lote y fecha de expiración
                    $productLot = ProductLot::where('product_id', $detail->product_id)
                        ->where('lot_number', $detail->lot_number)
                        ->where('expiration_date', $detail->expiration_date)
                        ->where('supplier_id', $invoice->supplier_id)
                        ->first();

                    if ($productLot) {
                        $productLot->update(['location' => $detailData['location']]);
                    }
                }
            }

            $invoice->update([
                'status' => 'ordered',
                'ordered_by' => Auth::id()
            ]);

            return $invoice->fresh(['details.product', 'supplier', 'uploadedBy', 'registeredBy', 'loadedBy', 'orderedBy']);
        });
    }

    public function updateToPendingStatus(Invoice $invoice): array
    {
        if ($invoice->status === 'pending') {
            \Log::warning('Attempt to set already pending invoice to pending', ['invoice_id' => $invoice->id]);
            return ['status' => false, 'message' => null];
        }

        try {
            DB::transaction(function () use ($invoice) {
                $detailIds = $invoice->details()->pluck('auto_order_details_id')->filter();

                if ($detailIds->isNotEmpty()) {
                    AutoOrderDetail::whereIn('id', $detailIds)
                        ->update(['status' => 0, 'received' => null]);
                }

                if ($invoice->autoOrder) {
                    $orderId = $invoice->autoOrder->id;
                    $counts = DB::table('auto_order_details')
                        ->where('order_id', $orderId)
                        ->selectRaw('COUNT(*) as total, SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) as completed')
                        ->first();

                    if ($counts->total > 0 && $counts->total === $counts->completed) {
                        DB::table('auto_orders')
                            ->where('id', $orderId)
                            ->update(['status' => 1]);
                    }
                }

                $invoice->update(['status' => 'pending']);
            });

            return ['status' => true, 'message' => null];
        } catch (Exception $e) {
            \Log::error('Return invoice to pending failed', [
                'invoice_id' => $invoice->id,
                'error' => $e->getMessage()
            ]);
            return ['status' => false, 'message' => null];
        }
    }

    public function uploadInvoicePhoto(Invoice $invoice, $file): Invoice
    {
        return DB::transaction(function () use ($invoice, $file) {
            // Eliminar foto anterior si existe
            if ($invoice->invoice_photo) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($invoice->invoice_photo);
            }

            $path = $file->store('invoice_photos', 'public');

            $invoice->update(['invoice_photo' => $path]);

            return $invoice->fresh();
        });
    }

    public function bulkMarkAsOrdered(array $filters = [], ?int $userId = null): int
    {
        return DB::transaction(function () use ($filters, $userId) {
            $query = Invoice::query()->where('status', 'to_order');

            if (!empty($filters['invoice_ids'])) {
                $query->whereIn('id', $filters['invoice_ids']);
            } else {
                if (!empty($filters['supplierId'])) {
                    $query->where('supplier_id', $filters['supplierId']);
                }
                if (!empty($filters['startDate'])) {
                    $query->whereDate('created_invoice_date', '>=', $filters['startDate']);
                }
                if (!empty($filters['endDate'])) {
                    $query->whereDate('created_invoice_date', '<=', $filters['endDate']);
                }
                if (!empty($filters['q'])) {
                    $search = trim((string) $filters['q']);
                    $query->where(function ($q) use ($search) {
                        $q->where('invoice_number', 'like', "%{$search}%")
                            ->orWhere('control_number', 'like', "%{$search}%");
                    });
                }
            }

            $invoices = $query->with('details')->get();
            if ($invoices->isEmpty()) {
                return 0;
            }

            $user = $userId ?? Auth::id();
            $count = 0;

            foreach ($invoices as $invoice) {
                foreach ($invoice->details as $detail) {
                    $location = !empty($detail->location) ? $detail->location : 'N/A';
                    if (empty($detail->location)) {
                        $detail->update(['location' => $location]);
                    }

                    // Actualizar ubicación en el lote correspondiente si existe y no tiene ubicación
                    $productLot = ProductLot::where('product_id', $detail->product_id)
                        ->where('lot_number', $detail->lot_number)
                        ->where('expiration_date', $detail->expiration_date)
                        ->where('supplier_id', $invoice->supplier_id)
                        ->first();

                    if ($productLot && empty($productLot->location)) {
                        $productLot->update(['location' => $location]);
                    }
                }

                $invoice->update([
                    'status' => 'ordered',
                    'ordered_by' => $user,
                ]);

                $count++;
            }

            return $count;
        });
    }
}