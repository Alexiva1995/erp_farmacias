<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Models\ExchangeRate;
use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Catalog\MasterCatalogService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Servicio para previsualizar, enlazar productos por inventario o escáner e importar facturas desde JSON o documentos extraídos.
 */
class InvoicesJsonImportService
{
    public const TEMP_DOCS_DIR = 'imports/invoice-docs-tmp';

    /**
     * @var array<int, string>
     */
    private const ALLOWED_CURRENCIES = ['Bs', 'USD', 'COP'];

    /**
     * @var array<int, string>
     */
    private const ALLOWED_DOC_EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp'];

    public function __construct(
        protected MasterCatalogService $masterCatalogService
    ) {}

    /**
     * Lista los proveedores activos del tenant para selección o corrección manual.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listSuppliers(): array
    {
        return Supplier::query()
            ->select(['id', 'name', 'social_reason', 'rif'])
            ->where(function ($query) {
                $query->where('is_active', true)->orWhereNull('is_active');
            })
            ->orderBy('name')
            ->get()
            ->map(static fn (Supplier $supplier): array => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'social_reason' => $supplier->social_reason,
                'rif' => $supplier->rif,
                'label' => trim($supplier->name . ($supplier->rif ? " ({$supplier->rif})" : '')),
            ])
            ->values()
            ->all();
    }

    /**
     * Busca productos existentes en el inventario del tenant para enlace manual.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchProducts(string $query = '', int $limit = 20): array
    {
        $term = trim($query);
        $builder = Product::query()
            ->select(['id', 'name', 'barcode', 'active_ingredient', 'stock', 'unit_cost', 'sale_price', 'iva']);

        if ($term !== '') {
            $like = '%' . $term . '%';
            $builder->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('barcode', 'like', $like)
                    ->orWhere('active_ingredient', 'like', $like);
            });
        }

        return $builder
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (Product $product): array => $this->formatInventoryProduct($product))
            ->values()
            ->all();
    }

    /**
     * Busca un producto por código de barras primero en el inventario del tenant y luego en el Catálogo Maestro.
     *
     * @return array<string, mixed>
     */
    public function lookupByBarcode(string $barcode): array
    {
        $cleanBarcode = trim($barcode);
        if ($cleanBarcode === '') {
            return [
                'found' => false,
                'source' => 'none',
                'barcode' => '',
                'product' => null,
            ];
        }

        $inventoryProduct = Product::withoutGlobalScopes()
            ->withTrashed()
            ->select(['id', 'name', 'barcode', 'active_ingredient', 'stock', 'unit_cost', 'sale_price', 'iva', 'deleted_at', 'is_pending_approval'])
            ->where('barcode', $cleanBarcode)
            ->first();

        if ($inventoryProduct) {
            return [
                'found' => true,
                'source' => 'inventory',
                'barcode' => $cleanBarcode,
                'product' => $this->formatInventoryProduct($inventoryProduct),
            ];
        }

        try {
            $master = $this->masterCatalogService->lookupByBarcode($cleanBarcode);
            if (!empty($master['found']) && !empty($master['product'])) {
                $masterProduct = $master['product'];

                return [
                    'found' => true,
                    'source' => 'master',
                    'barcode' => $cleanBarcode,
                    'product' => [
                        'id' => null,
                        'name' => (string) ($masterProduct['name'] ?? ''),
                        'barcode' => (string) ($masterProduct['barcode'] ?? $cleanBarcode),
                        'active_ingredient' => $masterProduct['active_ingredient'] ?? null,
                        'iva' => (float) ($masterProduct['iva'] ?? 0) > 0,
                        'stock' => 0,
                        'unit_cost' => 0,
                        'label' => trim(($masterProduct['name'] ?? '') . " [{$cleanBarcode}]"),
                    ],
                ];
            }
        } catch (\Throwable) {
            // Si master_catalog no está disponible, continuar como código nuevo
        }

        return [
            'found' => false,
            'source' => 'none',
            'barcode' => $cleanBarcode,
            'product' => null,
        ];
    }

    /**
     * Analiza un archivo JSON de facturas y realiza el matching inicial contra proveedores y productos.
     *
     * @return array<string, mixed>
     */
    public function preview(string $fullPath): array
    {
        $decoded = $this->decodeJsonFile($fullPath);
        $rawInvoices = $decoded['invoices'] ?? (array_is_list($decoded) ? $decoded : null);

        if (!is_array($rawInvoices) || empty($rawInvoices)) {
            throw new InvalidArgumentException('El archivo JSON no contiene facturas válidas en la clave "invoices".');
        }

        return $this->previewFromInvoices($rawInvoices);
    }

    /**
     * Analiza un arreglo de facturas estructuradas (proveniente de JSON o extracción IA)
     * y realiza el matching inicial contra proveedores y productos del tenant.
     *
     * @param array<int, mixed> $rawInvoices
     * @return array<string, mixed>
     */
    public function previewFromInvoices(array $rawInvoices): array
    {
        if (empty($rawInvoices)) {
            throw new InvalidArgumentException('No se recibieron facturas válidas para previsualizar.');
        }

        $suppliers = $this->listSuppliers();
        $existingInvoiceNumbers = Invoice::query()
            ->where('status', '!=', 'deleted')
            ->pluck('invoice_number')
            ->map(static fn ($num): string => trim((string) $num))
            ->flip()
            ->all();

        $catalogProducts = Product::query()
            ->select(['id', 'name', 'barcode', 'active_ingredient', 'stock', 'unit_cost', 'sale_price', 'iva'])
            ->get();

        $byBarcode = [];
        $indexedProducts = [];
        foreach ($catalogProducts as $product) {
            $formatted = $this->formatInventoryProduct($product);
            $barcode = trim((string) ($product->barcode ?? ''));
            if ($barcode !== '') {
                $byBarcode[$barcode] = $formatted;
            }
            $normalized = $this->normalizeText((string) $product->name);
            $indexedProducts[] = [
                'product' => $formatted,
                'normalized' => $normalized,
                'tokens' => $this->tokenize($normalized),
            ];
        }

        $stats = [
            'total_invoices' => 0,
            'duplicates_in_db' => 0,
            'total_items' => 0,
            'matched_items' => 0,
            'review_items' => 0,
            'unmatched_items' => 0,
        ];

        $warnings = [];
        $preparedInvoices = [];
        $ratesCache = [];

        foreach ($rawInvoices as $invIndex => $rawInvoice) {
            if (!is_array($rawInvoice)) {
                continue;
            }

            $invoiceNumber = trim((string) ($rawInvoice['invoice_number'] ?? ''));
            if ($invoiceNumber === '') {
                throw new InvalidArgumentException('La factura en la posición #' . ($invIndex + 1) . ' no tiene número de factura.');
            }

            $createdDate = $this->parseDateString((string) ($rawInvoice['created_invoice_date'] ?? date('Y-m-d')));
            $defaultPaymentDate = Carbon::parse($createdDate)->addMonthNoOverflow()->format('Y-m-d');

            $currency = $this->normalizeCurrency((string) ($rawInvoice['currency'] ?? 'Bs'));
            $exchangeRate = (float) ($rawInvoice['exchange_rate'] ?? 0);
            if ($currency === 'USD') {
                $exchangeRate = 1.0;
            } elseif ($exchangeRate <= 0) {
                $systemRate = $this->resolveSystemExchangeRate($currency, $ratesCache);
                if ($systemRate !== null && $systemRate > 0) {
                    $exchangeRate = $systemRate;
                    $warnings[] = "La factura #{$invoiceNumber} no indicó tasa de cambio; se usó la tasa del sistema ({$exchangeRate}) para {$currency}.";
                } else {
                    $warnings[] = "La factura #{$invoiceNumber} no indicó tasa de cambio y no hay tasa configurada en el sistema para {$currency}.";
                }
            }

            $exemptAmount = round((float) ($rawInvoice['exempt_amount'] ?? 0), 2);
            $taxableBase = round((float) ($rawInvoice['taxable_base'] ?? 0), 2);
            $taxAmount = round((float) ($rawInvoice['tax_amount'] ?? 0), 2);
            $totalAmount = round((float) ($rawInvoice['total_amount'] ?? ($exemptAmount + $taxableBase + $taxAmount)), 2);
            if ($currency === 'USD') {
                $totalUsd = $totalAmount;
            } else {
                $totalUsd = isset($rawInvoice['total_usd']) && (float) $rawInvoice['total_usd'] > 0
                    ? round((float) $rawInvoice['total_usd'], 2)
                    : ($exchangeRate > 0 ? round($totalAmount / $exchangeRate, 2) : 0.0);
            }

            $matchedSupplier = $this->matchSupplier(
                $suppliers,
                (string) ($rawInvoice['supplier_rif'] ?? ''),
                (string) ($rawInvoice['supplier_name'] ?? '')
            );

            $isDuplicate = isset($existingInvoiceNumbers[$invoiceNumber]);
            if ($isDuplicate) {
                $stats['duplicates_in_db']++;
                $warnings[] = "La factura #{$invoiceNumber} ya existe registrada en el sistema.";
            }

            if (!$matchedSupplier) {
                $warnings[] = "La factura #{$invoiceNumber} no encontró proveedor automático; seleccione el proveedor manualmente.";
            }

            $rawItems = is_array($rawInvoice['items'] ?? null) ? $rawInvoice['items'] : [];
            $preparedItems = [];

            foreach ($rawItems as $itemIndex => $rawItem) {
                if (!is_array($rawItem)) {
                    continue;
                }

                $description = trim((string) ($rawItem['description'] ?? ''));
                $itemBarcode = trim((string) ($rawItem['barcode'] ?? ''));
                $quantity = (float) ($rawItem['quantity'] ?? 0);
                $unitCostBs = round((float) ($rawItem['unit_cost_bs'] ?? $rawItem['unit_cost'] ?? 0), 2);
                $totalCostBs = round((float) ($rawItem['total_cost_bs'] ?? $rawItem['total_cost'] ?? ($quantity * $unitCostBs)), 2);
                $taxEnabled = (bool) ($rawItem['tax_enabled'] ?? false);

                $match = $this->matchProduct($description, $itemBarcode, $byBarcode, $indexedProducts);

                $stats['total_items']++;
                if ($match['status'] === 'matched') {
                    $stats['matched_items']++;
                } elseif ($match['status'] === 'review') {
                    $stats['review_items']++;
                } else {
                    $stats['unmatched_items']++;
                }

                $preparedItems[] = [
                    'row_key' => "{$invIndex}-{$itemIndex}",
                    'supplier_code' => trim((string) ($rawItem['supplier_code'] ?? '')),
                    'description' => $description,
                    'quantity' => $quantity,
                    'lot_number' => trim((string) ($rawItem['lot_number'] ?? '')),
                    'expiration_date' => $this->normalizeExpirationDate((string) ($rawItem['expiration_date'] ?? '')),
                    'unit_cost_bs' => $unitCostBs,
                    'total_cost_bs' => $totalCostBs,
                    'unit_cost_usd_ref' => $currency === 'USD'
                        ? round($unitCostBs, 4)
                        : ($exchangeRate > 0 ? round($unitCostBs / $exchangeRate, 4) : 0.0),
                    'tax_enabled' => $taxEnabled,
                    'match_status' => $match['status'],
                    'match_score' => $match['score'],
                    'mode' => $match['status'] === 'unmatched' ? 'create' : 'link',
                    'product_id' => $match['product']['id'] ?? null,
                    'selected_product' => $match['product'],
                    'candidates' => $match['candidates'],
                    'new_barcode' => $itemBarcode,
                    'new_name' => $this->cleanProductName($description),
                    'new_active_ingredient' => '',
                    'barcode_source' => $itemBarcode !== '' ? 'json' : 'none',
                ];
            }

            $stats['total_invoices']++;
            $preparedInvoices[] = [
                'invoice_key' => (string) $invIndex,
                'supplier_id' => $matchedSupplier['id'] ?? null,
                'supplier_name_raw' => trim((string) ($rawInvoice['supplier_name'] ?? '')),
                'supplier_rif_raw' => trim((string) ($rawInvoice['supplier_rif'] ?? '')),
                'invoice_number' => $invoiceNumber,
                'control_number' => trim((string) ($rawInvoice['control_number'] ?? '')),
                'created_invoice_date' => $createdDate,
                'received_date' => $createdDate,
                'exp_date' => $this->parseDateString((string) ($rawInvoice['exp_date'] ?? $defaultPaymentDate)),
                'payment_date' => $this->parseDateString((string) ($rawInvoice['payment_date'] ?? $defaultPaymentDate)),
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'exempt_amount' => $exemptAmount,
                'taxable_base' => $taxableBase,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'total_usd' => $totalUsd,
                'temp_file_token' => isset($rawInvoice['temp_file_token']) && is_string($rawInvoice['temp_file_token'])
                    ? trim($rawInvoice['temp_file_token'])
                    : null,
                'is_duplicate' => $isDuplicate,
                'items' => $preparedItems,
            ];
        }

        return [
            'summary' => $stats,
            'invoices' => $preparedInvoices,
            'suppliers' => $suppliers,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Crea los productos nuevos confirmados, las facturas en Bs y sus renglones.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function execute(array $payload): array
    {
        $dryRun = (bool) ($payload['dry_run'] ?? false);
        $skipDuplicates = array_key_exists('skip_duplicates', $payload) ? (bool) $payload['skip_duplicates'] : true;
        $invoicesData = $payload['invoices'] ?? [];

        $stats = [
            'invoices_processed' => 0,
            'invoices_created' => 0,
            'skipped_duplicates' => 0,
            'products_linked' => 0,
            'products_created' => 0,
            'details_created' => 0,
        ];
        $warnings = [];
        $createdInvoices = [];
        $tempTokensToDelete = [];
        $ratesCache = [];

        $run = function () use ($invoicesData, $dryRun, $skipDuplicates, &$stats, &$warnings, &$createdInvoices, &$tempTokensToDelete, &$ratesCache): void {
            $existingNumbers = Invoice::query()
                ->where('status', '!=', 'deleted')
                ->pluck('invoice_number')
                ->map(static fn ($num): string => trim((string) $num))
                ->flip()
                ->all();

            $createdProductsByBarcode = [];
            $existingProductsByBarcode = Product::withoutGlobalScopes()
                ->withTrashed()
                ->select(['id', 'barcode', 'deleted_at', 'is_pending_approval'])
                ->whereNotNull('barcode')
                ->where('barcode', '!=', '')
                ->get()
                ->keyBy(static fn (Product $p): string => trim((string) $p->barcode));

            $hasIsExpense = Schema::hasColumn('invoices', 'is_expense');
            $hasIslr = Schema::hasColumn('invoices', 'has_islr_retention');
            $hasIsFiscal = Schema::hasColumn('invoices', 'is_fiscal');
            $userId = Auth::id();

            foreach ($invoicesData as $invoiceRow) {
                $stats['invoices_processed']++;
                $invoiceNumber = trim((string) $invoiceRow['invoice_number']);

                if (isset($existingNumbers[$invoiceNumber])) {
                    if ($skipDuplicates) {
                        $stats['skipped_duplicates']++;
                        $warnings[] = "Factura #{$invoiceNumber} omitida por duplicado.";
                        continue;
                    }

                    throw new InvalidArgumentException("La factura #{$invoiceNumber} ya existe en el sistema.");
                }

                $currency = $this->normalizeCurrency((string) ($invoiceRow['currency'] ?? 'Bs'));
                $exchangeRate = (float) ($invoiceRow['exchange_rate'] ?? 0);
                if ($currency === 'USD') {
                    $exchangeRate = 1.0;
                } elseif ($exchangeRate <= 0) {
                    $systemRate = $this->resolveSystemExchangeRate($currency, $ratesCache);
                    if ($systemRate === null || $systemRate <= 0) {
                        throw new InvalidArgumentException("La factura #{$invoiceNumber} requiere una tasa de cambio válida para {$currency}.");
                    }
                    $exchangeRate = $systemRate;
                    $warnings[] = "Factura #{$invoiceNumber}: se aplicó la tasa del sistema ({$exchangeRate}) para {$currency}.";
                }

                $totalAmount = round((float) $invoiceRow['total_amount'], 2);
                if ($currency === 'USD') {
                    $totalUsd = $totalAmount;
                } else {
                    $totalUsd = isset($invoiceRow['total_usd']) && (float) $invoiceRow['total_usd'] > 0
                        ? round((float) $invoiceRow['total_usd'], 2)
                        : round($totalAmount / $exchangeRate, 2);
                }

                $resolvedDetails = [];
                foreach ($invoiceRow['items'] as $index => $itemRow) {
                    $mode = (string) ($itemRow['mode'] ?? 'link');
                    $productId = null;

                    if ($mode === 'link') {
                        $productId = isset($itemRow['product_id']) ? (int) $itemRow['product_id'] : null;
                        if (!$productId) {
                            throw new InvalidArgumentException("La factura #{$invoiceNumber}, renglón #" . ($index + 1) . ' no tiene producto enlazado.');
                        }
                        $stats['products_linked']++;
                    } else {
                        $barcode = trim((string) ($itemRow['new_barcode'] ?? ''));
                        $name = trim((string) ($itemRow['new_name'] ?? ''));
                        if ($barcode === '' || $name === '') {
                            throw new InvalidArgumentException("La factura #{$invoiceNumber}, renglón #" . ($index + 1) . ' requiere código de barras y nombre para crear el producto.');
                        }

                        if (isset($createdProductsByBarcode[$barcode])) {
                            $productId = $createdProductsByBarcode[$barcode];
                            $stats['products_linked']++;
                        } elseif ($existingProductsByBarcode->has($barcode)) {
                            /** @var Product $existingProduct */
                            $existingProduct = $existingProductsByBarcode->get($barcode);
                            if (!$dryRun) {
                                if ($existingProduct->trashed()) {
                                    $existingProduct->restore();
                                }
                                if ($existingProduct->is_pending_approval) {
                                    // Solo liberar cuarentena si el código ya existe homologado en master_catalog
                                    $existsInMaster = false;
                                    try {
                                        $lookup = $this->masterCatalogService->lookupByBarcode($barcode);
                                        $existsInMaster = !empty($lookup['found']) && !empty($lookup['product']);
                                    } catch (\Throwable) {
                                        $existsInMaster = false;
                                    }
                                    if ($existsInMaster) {
                                        $existingProduct->update(['is_pending_approval' => false]);
                                    }
                                }
                            }
                            $productId = (int) $existingProduct->id;
                            $stats['products_linked']++;
                        } else {
                            $itemCost = (float) ($itemRow['unit_cost_bs'] ?? 0);
                            $unitCostUsd = $currency === 'USD'
                                ? round($itemCost, 4)
                                : ($exchangeRate > 0 ? round($itemCost / $exchangeRate, 4) : 0.0);
                            if ($dryRun) {
                                $fakeId = -1 * (count($createdProductsByBarcode) + 1);
                                $createdProductsByBarcode[$barcode] = $fakeId;
                                $productId = $fakeId;
                            } else {
                                $newProduct = $this->createProductFromImport(
                                    $barcode,
                                    $name,
                                    trim((string) ($itemRow['new_active_ingredient'] ?? '')),
                                    $unitCostUsd,
                                    (bool) ($itemRow['tax_enabled'] ?? false)
                                );
                                $productId = $newProduct->id;
                                $createdProductsByBarcode[$barcode] = $productId;
                                $existingProductsByBarcode->put($barcode, $newProduct);
                            }
                            $stats['products_created']++;
                        }
                    }

                    $resolvedDetails[] = [
                        'product_id' => $productId,
                        'quantity' => (float) $itemRow['quantity'],
                        'unit_cost' => round((float) $itemRow['unit_cost_bs'], 2),
                        'total_cost' => round((float) $itemRow['total_cost_bs'], 2),
                        'lot_number' => trim((string) ($itemRow['lot_number'] ?? '')) ?: null,
                        'expiration_date' => !empty($itemRow['expiration_date']) ? (string) $itemRow['expiration_date'] : null,
                        'tax_enabled' => (bool) ($itemRow['tax_enabled'] ?? false),
                        'display_order' => $index,
                    ];
                }

                if (!$dryRun) {
                    $invoicePhotoPath = null;
                    $tempToken = trim((string) ($invoiceRow['temp_file_token'] ?? ''));
                    if ($tempToken !== '') {
                        $promoted = $this->promoteTemporaryDocument($tempToken);
                        if ($promoted !== null) {
                            $invoicePhotoPath = $promoted;
                            $tempTokensToDelete[] = $tempToken;
                        } else {
                            $warnings[] = "Factura #{$invoiceNumber}: no se encontró el documento temporal para adjuntar.";
                        }
                    }

                    $invoiceAttributes = [
                        'supplier_id' => (int) $invoiceRow['supplier_id'],
                        'invoice_number' => $invoiceNumber,
                        'control_number' => trim((string) ($invoiceRow['control_number'] ?? '')) ?: $invoiceNumber,
                        'created_invoice_date' => (string) $invoiceRow['created_invoice_date'],
                        'received_date' => (string) ($invoiceRow['received_date'] ?? $invoiceRow['created_invoice_date']),
                        'exp_date' => (string) $invoiceRow['exp_date'],
                        'payment_date' => (string) $invoiceRow['payment_date'],
                        'currency' => $currency,
                        'exchange_rate' => $exchangeRate,
                        'exempt_amount' => round((float) ($invoiceRow['exempt_amount'] ?? 0), 2),
                        'taxable_base' => round((float) ($invoiceRow['taxable_base'] ?? 0), 2),
                        'tax_amount' => round((float) ($invoiceRow['tax_amount'] ?? 0), 2),
                        'total_amount' => $totalAmount,
                        'total_usd' => $totalUsd,
                        'status' => 'pending',
                        'status_payment' => 0,
                        'registered_by' => $userId,
                        'uploaded_by' => $userId,
                    ];

                    if ($invoicePhotoPath !== null) {
                        $invoiceAttributes['invoice_photo'] = $invoicePhotoPath;
                    }

                    if ($hasIsExpense) {
                        $invoiceAttributes['is_expense'] = false;
                    }
                    if ($hasIslr) {
                        $invoiceAttributes['has_islr_retention'] = false;
                    }
                    if ($hasIsFiscal) {
                        $invoiceAttributes['is_fiscal'] = true;
                    }

                    $invoice = Invoice::create($invoiceAttributes);

                    foreach ($resolvedDetails as $detailAttributes) {
                        $detailAttributes['invoice_id'] = $invoice->id;
                        InvoiceDetail::create($detailAttributes);
                        $stats['details_created']++;
                    }

                    $existingNumbers[$invoiceNumber] = true;
                    $createdInvoices[] = [
                        'id' => $invoice->id,
                        'invoice_number' => $invoice->invoice_number,
                        'currency' => $invoice->currency,
                        'total_amount' => (float) $invoice->total_amount,
                        'total_usd' => (float) $invoice->total_usd,
                        'invoice_photo' => $invoice->invoice_photo,
                        'payment_date' => $invoice->payment_date?->format('Y-m-d'),
                    ];
                } else {
                    $stats['details_created'] += count($resolvedDetails);
                    $createdInvoices[] = [
                        'id' => null,
                        'invoice_number' => $invoiceNumber,
                        'currency' => $currency,
                        'total_amount' => $totalAmount,
                        'total_usd' => $totalUsd,
                        'invoice_photo' => null,
                        'payment_date' => (string) $invoiceRow['payment_date'],
                    ];
                }

                $stats['invoices_created']++;
            }
        };

        if ($dryRun) {
            $run();
        } else {
            DB::transaction($run);

            // Eliminar documentos temporales solo después de confirmar la transacción
            foreach (array_unique($tempTokensToDelete) as $token) {
                $this->deleteTemporaryDocument($token);
            }
        }

        return [
            'stats' => $stats,
            'created_invoices' => $createdInvoices,
            'warnings' => array_values(array_unique($warnings)),
        ];
    }

    /**
     * Crea un nuevo producto confirmado con código de barras real.
     */
    private function createProductFromImport(
        string $barcode,
        string $name,
        string $activeIngredient,
        float $unitCostUsd,
        bool $taxEnabled
    ): Product {
        // Sanear barcode antes de consultar o guardar
        $cleanBarcode = $this->sanitizeBarcode($barcode);
        $masterData = null;
        if ($cleanBarcode !== null) {
            try {
                $lookup = $this->masterCatalogService->lookupByBarcode($cleanBarcode);
                if (!empty($lookup['found']) && !empty($lookup['product'])) {
                    $masterData = $lookup['product'];
                }
            } catch (\Throwable) {
                $masterData = null;
            }
        }

        $finalName = mb_strtoupper(trim($name));
        if ($masterData && !empty($masterData['name'])) {
            $finalName = mb_strtoupper(trim((string) $masterData['name']));
        }

        $finalActiveIngredient = $activeIngredient !== ''
            ? mb_strtoupper($activeIngredient)
            : (!empty($masterData['active_ingredient']) ? mb_strtoupper((string) $masterData['active_ingredient']) : null);

        // Si no existe en Master, dejar en cuarentena (is_pending_approval = true) hasta homologarse
        $isPendingApproval = $masterData === null;

        return Product::create([
            'barcode' => $cleanBarcode,
            'name' => $finalName,
            'active_ingredient' => $finalActiveIngredient,
            'unit_cost' => $unitCostUsd,
            'sale_price' => $unitCostUsd,
            'iva' => $taxEnabled ? 1 : ((float) ($masterData['iva'] ?? 0) > 0 ? 1 : 0),
            'psychotropic' => (bool) ($masterData['psychotropic'] ?? false),
            'is_colombian_origin' => false,
            'presentation' => $masterData['presentation'] ?? 1,
            'unit_of_measure' => $masterData['unit_of_measure'] ?? 'und',
            'stock' => 0,
            'sales_average' => 0,
            'is_pending_approval' => $isPendingApproval,
        ]);
    }

    /**
     * Limpia y normaliza un código de barras recibido en importación/carga manual.
     */
    private function sanitizeBarcode(?string $raw): ?string
    {
        $clean = trim((string) ($raw ?? ''));
        $clean = preg_replace('/\s+/', '', $clean) ?? '';
        if ($clean === '' || $clean === '.' || $clean === '0' || strtolower($clean) === 'null' || strtolower($clean) === 'n/a') {
            return null;
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatInventoryProduct(Product $product): array
    {
        $barcode = trim((string) ($product->barcode ?? ''));

        return [
            'id' => $product->id,
            'name' => (string) $product->name,
            'barcode' => $barcode,
            'active_ingredient' => $product->active_ingredient,
            'stock' => (float) ($product->stock ?? 0),
            'unit_cost' => (float) ($product->unit_cost ?? 0),
            'iva' => (bool) ($product->iva ?? false),
            'label' => trim($product->name . ($barcode !== '' ? " [{$barcode}]" : '') . ' (Stock: ' . (int) ($product->stock ?? 0) . ')'),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $suppliers
     * @return array<string, mixed>|null
     */
    private function matchSupplier(array $suppliers, string $rif, string $name): ?array
    {
        $cleanRif = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($rif));
        if ($cleanRif !== '') {
            foreach ($suppliers as $supplier) {
                $supRif = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) ($supplier['rif'] ?? '')));
                if ($supRif !== '' && $supRif === $cleanRif) {
                    return $supplier;
                }
            }
        }

        $cleanName = $this->normalizeText($name);
        if ($cleanName === '') {
            return null;
        }

        $best = null;
        $bestScore = 0.0;
        foreach ($suppliers as $supplier) {
            $supName = $this->normalizeText((string) ($supplier['name'] ?? ''));
            $supSocial = $this->normalizeText((string) ($supplier['social_reason'] ?? ''));
            similar_text($cleanName, $supName, $p1);
            similar_text($cleanName, $supSocial, $p2);
            $score = max($p1, $p2);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $supplier;
            }
        }

        return $bestScore >= 65.0 ? $best : null;
    }

    /**
     * @param array<string, array<string, mixed>> $byBarcode
     * @param array<int, array<string, mixed>> $indexedProducts
     * @return array<string, mixed>
     */
    private function matchProduct(string $description, string $barcode, array $byBarcode, array $indexedProducts): array
    {
        if ($barcode !== '' && isset($byBarcode[$barcode])) {
            return [
                'status' => 'matched',
                'score' => 100,
                'product' => $byBarcode[$barcode],
                'candidates' => [$byBarcode[$barcode]],
            ];
        }

        $normalizedQuery = $this->normalizeText($description);
        $queryTokens = $this->tokenize($normalizedQuery);
        if ($normalizedQuery === '' || empty($queryTokens)) {
            return [
                'status' => 'unmatched',
                'score' => 0,
                'product' => null,
                'candidates' => [],
            ];
        }

        $scored = [];
        $firstToken = $queryTokens[0];

        foreach ($indexedProducts as $entry) {
            $tokens = $entry['tokens'];
            if (empty($tokens)) {
                continue;
            }

            $intersection = array_intersect($queryTokens, $tokens);
            $unionCount = count(array_unique(array_merge($queryTokens, $tokens)));
            if ($unionCount === 0 || empty($intersection)) {
                continue;
            }

            $jaccard = (count($intersection) / $unionCount) * 100;
            similar_text($normalizedQuery, $entry['normalized'], $similarPct);
            $bonus = ($tokens[0] === $firstToken) ? 10 : 0;
            $score = min(99, (int) round(($jaccard * 0.55) + ($similarPct * 0.45) + $bonus));

            if ($score >= 45) {
                $scored[] = [
                    'score' => $score,
                    'product' => $entry['product'],
                ];
            }
        }

        usort($scored, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        $top = array_slice($scored, 0, 3);
        $best = $top[0] ?? null;

        if (!$best || $best['score'] < 55) {
            return [
                'status' => 'unmatched',
                'score' => $best['score'] ?? 0,
                'product' => null,
                'candidates' => array_map(static fn (array $c): array => $c['product'], $top),
            ];
        }

        return [
            'status' => $best['score'] >= 85 ? 'matched' : 'review',
            'score' => $best['score'],
            'product' => $best['product'],
            'candidates' => array_map(static fn (array $c): array => $c['product'], $top),
        ];
    }

    private function normalizeText(string $text): string
    {
        $upper = mb_strtoupper(trim($text));
        $upper = preg_replace('/\((E|G|M)\)\s*$/u', '', $upper) ?? $upper;
        $upper = str_replace(['Á', 'É', 'Í', 'Ó', 'Ú', 'Ñ'], ['A', 'E', 'I', 'O', 'U', 'N'], $upper);
        $upper = preg_replace('/[^A-Z0-9\s]/', ' ', $upper) ?? $upper;

        return trim(preg_replace('/\s+/', ' ', $upper) ?? $upper);
    }

    /**
     * @return array<int, string>
     */
    private function tokenize(string $normalized): array
    {
        if ($normalized === '') {
            return [];
        }

        $parts = explode(' ', $normalized);

        return array_values(array_filter($parts, static fn (string $token): bool => mb_strlen($token) >= 2));
    }

    private function cleanProductName(string $description): string
    {
        $cleaned = mb_strtoupper(trim($description));
        $cleaned = preg_replace('/\s*\((E|G|M)\)\s*$/u', '', $cleaned) ?? $cleaned;

        return trim(preg_replace('/\s+/', ' ', $cleaned) ?? $cleaned);
    }

    private function parseDateString(string $date): string
    {
        $clean = trim($date);
        if ($clean === '') {
            return date('Y-m-d');
        }

        try {
            return Carbon::parse($clean)->format('Y-m-d');
        } catch (\Throwable) {
            return date('Y-m-d');
        }
    }

    private function normalizeExpirationDate(string $exp): ?string
    {
        $clean = trim($exp);
        if ($clean === '') {
            return null;
        }

        if (preg_match('/^(\d{2})[-\/](\d{2})$/', $clean, $matches)) {
            $month = (int) $matches[1];
            $year = 2000 + (int) $matches[2];
            if ($month >= 1 && $month <= 12) {
                return Carbon::createFromDate($year, $month, 1)->endOfMonth()->format('Y-m-d');
            }
        }

        try {
            return Carbon::parse($clean)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Almacena temporalmente documentos (PDF/imagen), los analiza con IA y devuelve la vista previa unificada.
     *
     * @param array<int, UploadedFile> $uploadedFiles
     * @return array<string, mixed>
     */
    public function previewFromDocuments(array $uploadedFiles, InvoiceDocumentAiService $aiService): array
    {
        if (empty($uploadedFiles)) {
            throw new InvalidArgumentException('No se recibieron documentos de factura para analizar.');
        }

        $storedTokens = [];
        $tempDocuments = [];
        $rawInvoices = [];
        $aiWarnings = [];
        $modelsUsed = [];

        try {
            foreach ($uploadedFiles as $file) {
                $stored = $this->storeTemporaryDocument($file);
                $storedTokens[] = $stored['token'];

                $extracted = $aiService->extractFromFile(
                    $stored['path'],
                    $stored['mime_type'],
                    $stored['token']
                );

                foreach ($extracted['invoices'] as $invoice) {
                    $rawInvoices[] = $invoice;
                }

                foreach ($extracted['warnings'] as $warning) {
                    $aiWarnings[] = $warning;
                }

                if (!empty($extracted['model_used'])) {
                    $modelsUsed[] = $extracted['model_used'];
                }

                $tempDocuments[$stored['token']] = [
                    'token' => $stored['token'],
                    'original_name' => $stored['original_name'],
                    'mime_type' => $stored['mime_type'],
                    'preview_url' => $stored['preview_url'],
                ];
            }

            $preview = $this->previewFromInvoices($rawInvoices);

            // Adjuntar URL de vista previa a cada factura proveniente de un documento temporal
            foreach ($preview['invoices'] as &$preparedInvoice) {
                $token = (string) ($preparedInvoice['temp_file_token'] ?? '');
                $preparedInvoice['preview_url'] = ($token !== '' && isset($tempDocuments[$token]))
                    ? $tempDocuments[$token]['preview_url']
                    : null;
            }
            unset($preparedInvoice);

            $uniqueWarnings = array_values(array_unique(array_merge($aiWarnings, $preview['warnings'])));
            $uniqueModels = array_values(array_unique($modelsUsed));

            return [
                'summary' => $preview['summary'],
                'invoices' => $preview['invoices'],
                'suppliers' => $preview['suppliers'],
                'warnings' => $uniqueWarnings,
                'ai_warnings' => array_values(array_unique($aiWarnings)),
                'model_used' => !empty($uniqueModels) ? implode(', ', $uniqueModels) : null,
                'temp_documents' => array_values($tempDocuments),
            ];
        } catch (\Throwable $e) {
            foreach ($storedTokens as $token) {
                $this->deleteTemporaryDocument($token);
            }

            throw $e;
        }
    }

    /**
     * Guarda un PDF o imagen en almacenamiento temporal privado y retorna su token y metadatos.
     *
     * @return array{token: string, path: string, mime_type: string, original_name: string, preview_url: string}
     */
    public function storeTemporaryDocument(UploadedFile $file): array
    {
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->guessExtension() ?: ''));
        if ($extension === 'jpeg') {
            $extension = 'jpg';
        }
        if (!in_array($extension, self::ALLOWED_DOC_EXTENSIONS, true)) {
            throw new InvalidArgumentException("Formato de archivo no permitido: {$extension}");
        }

        $token = Str::uuid()->toString() . '.' . $extension;
        $relativePath = self::TEMP_DOCS_DIR . '/' . $token;
        Storage::disk('local')->putFileAs(self::TEMP_DOCS_DIR, $file, $token);

        return [
            'token' => $token,
            'path' => Storage::disk('local')->path($relativePath),
            'mime_type' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'original_name' => (string) $file->getClientOriginalName(),
            'preview_url' => '/api/configuration/data-import/ensalud/invoices/temp-document/' . $token,
        ];
    }

    /**
     * Retorna la ruta absoluta y mime type de un documento temporal validado.
     *
     * @return array{path: string, mime_type: string}|null
     */
    public function getTemporaryDocumentAbsolutePath(string $token): ?array
    {
        $relativePath = $this->resolveTempDocumentRelativePath($token);
        if ($relativePath === null) {
            return null;
        }

        $absolutePath = Storage::disk('local')->path($relativePath);
        if (!is_file($absolutePath)) {
            return null;
        }

        $extension = strtolower((string) pathinfo($absolutePath, PATHINFO_EXTENSION));
        $mimeType = match ($extension) {
            'pdf' => 'application/pdf',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return [
            'path' => $absolutePath,
            'mime_type' => $mimeType,
        ];
    }

    /**
     * Valida y retorna la ruta relativa en el disco local para un token de documento temporal.
     */
    public function resolveTempDocumentRelativePath(string $token): ?string
    {
        $cleanToken = basename(trim($token));
        if ($cleanToken === '' || $cleanToken !== trim($token)) {
            return null;
        }

        if (!preg_match('/^[a-zA-Z0-9._-]+$/', $cleanToken)) {
            return null;
        }

        $extension = strtolower((string) pathinfo($cleanToken, PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_DOC_EXTENSIONS, true)) {
            return null;
        }

        $relativePath = self::TEMP_DOCS_DIR . '/' . $cleanToken;
        if (!Storage::disk('local')->exists($relativePath)) {
            return null;
        }

        return $relativePath;
    }

    /**
     * Copia un documento temporal validado al almacenamiento definitivo de facturas.
     */
    private function promoteTemporaryDocument(string $token): ?string
    {
        $relativePath = $this->resolveTempDocumentRelativePath($token);
        if ($relativePath === null) {
            return null;
        }

        $extension = strtolower((string) pathinfo($relativePath, PATHINFO_EXTENSION));
        $targetPath = 'invoice_photos/' . Str::uuid()->toString() . '.' . $extension;
        $contents = Storage::disk('local')->get($relativePath);

        if ($contents === null || $contents === '') {
            return null;
        }

        Storage::disk('public')->put($targetPath, $contents);

        return $targetPath;
    }

    /**
     * Elimina un documento temporal del disco local.
     */
    private function deleteTemporaryDocument(string $token): void
    {
        $relativePath = $this->resolveTempDocumentRelativePath($token);
        if ($relativePath !== null) {
            Storage::disk('local')->delete($relativePath);
        }
    }

    /**
     * Normaliza el código de moneda a uno de los soportados por el ERP: Bs, USD, COP.
     */
    private function normalizeCurrency(string $rawCurrency): string
    {
        $normalized = mb_strtoupper(trim($rawCurrency));

        if (in_array($normalized, ['USD', 'US$', '$', 'DOLAR', 'DOLARES', 'DÓLAR', 'DÓLARES'], true)) {
            return 'USD';
        }

        if (in_array($normalized, ['COP', 'PESO', 'PESOS'], true)) {
            return 'COP';
        }

        if (in_array($normalized, ['BS', 'BS.', 'VES', 'VED', 'VEF', 'BOLIVAR', 'BOLIVARES', 'BOLÍVAR', 'BOLÍVARES'], true)) {
            return 'Bs';
        }

        return in_array($rawCurrency, self::ALLOWED_CURRENCIES, true) ? $rawCurrency : 'Bs';
    }

    /**
     * Obtiene la tasa de cambio configurada en exchange_rates con caché en memoria por petición.
     *
     * @param array<string, float|null> $cache
     */
    private function resolveSystemExchangeRate(string $currency, array &$cache): ?float
    {
        if ($currency === 'USD') {
            return 1.0;
        }

        $mappedCode = ['Bs' => 'BS'][$currency] ?? $currency;
        if (array_key_exists($mappedCode, $cache)) {
            return $cache[$mappedCode];
        }

        $rate = ExchangeRate::query()
            ->where('currency_code', $mappedCode)
            ->value('rate');

        $cache[$mappedCode] = ($rate !== null && (float) $rate > 0) ? (float) $rate : null;

        return $cache[$mappedCode];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonFile(string $fullPath): array
    {
        if (!is_file($fullPath)) {
            throw new InvalidArgumentException('No se pudo leer el archivo JSON subido.');
        }

        $content = file_get_contents($fullPath);
        if ($content === false || trim($content) === '') {
            throw new InvalidArgumentException('El archivo JSON está vacío.');
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('El archivo no tiene un formato JSON válido.');
        }

        return $decoded;
    }
}
