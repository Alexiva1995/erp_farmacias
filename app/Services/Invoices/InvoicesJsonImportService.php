<?php

declare(strict_types=1);

namespace App\Services\Invoices;

use App\Models\Invoice;
use App\Models\InvoiceDetail;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\Catalog\MasterCatalogService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Servicio para previsualizar, enlazar productos por inventario o escáner e importar facturas en Bs desde JSON.
 */
class InvoicesJsonImportService
{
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

            $exchangeRate = (float) ($rawInvoice['exchange_rate'] ?? 0);
            $exemptAmount = round((float) ($rawInvoice['exempt_amount'] ?? 0), 2);
            $taxableBase = round((float) ($rawInvoice['taxable_base'] ?? 0), 2);
            $taxAmount = round((float) ($rawInvoice['tax_amount'] ?? 0), 2);
            $totalAmount = round((float) ($rawInvoice['total_amount'] ?? ($exemptAmount + $taxableBase + $taxAmount)), 2);
            $totalUsd = isset($rawInvoice['total_usd']) && (float) $rawInvoice['total_usd'] > 0
                ? round((float) $rawInvoice['total_usd'], 2)
                : ($exchangeRate > 0 ? round($totalAmount / $exchangeRate, 2) : 0.0);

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
                    'unit_cost_usd_ref' => $exchangeRate > 0 ? round($unitCostBs / $exchangeRate, 4) : 0.0,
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
                'currency' => 'Bs',
                'exchange_rate' => $exchangeRate,
                'exempt_amount' => $exemptAmount,
                'taxable_base' => $taxableBase,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
                'total_usd' => $totalUsd,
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

        $run = function () use ($invoicesData, $dryRun, $skipDuplicates, &$stats, &$warnings, &$createdInvoices): void {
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

                $exchangeRate = (float) $invoiceRow['exchange_rate'];
                $totalAmount = round((float) $invoiceRow['total_amount'], 2);
                $totalUsd = isset($invoiceRow['total_usd']) && (float) $invoiceRow['total_usd'] > 0
                    ? round((float) $invoiceRow['total_usd'], 2)
                    : round($totalAmount / $exchangeRate, 2);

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
                            $unitCostUsd = $exchangeRate > 0 ? round(((float) $itemRow['unit_cost_bs']) / $exchangeRate, 4) : 0.0;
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
                    $invoiceAttributes = [
                        'supplier_id' => (int) $invoiceRow['supplier_id'],
                        'invoice_number' => $invoiceNumber,
                        'control_number' => trim((string) ($invoiceRow['control_number'] ?? '')) ?: $invoiceNumber,
                        'created_invoice_date' => (string) $invoiceRow['created_invoice_date'],
                        'received_date' => (string) ($invoiceRow['received_date'] ?? $invoiceRow['created_invoice_date']),
                        'exp_date' => (string) $invoiceRow['exp_date'],
                        'payment_date' => (string) $invoiceRow['payment_date'],
                        'currency' => 'Bs',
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
                        'total_amount' => (float) $invoice->total_amount,
                        'total_usd' => (float) $invoice->total_usd,
                        'payment_date' => $invoice->payment_date?->format('Y-m-d'),
                    ];
                } else {
                    $stats['details_created'] += count($resolvedDetails);
                    $createdInvoices[] = [
                        'id' => null,
                        'invoice_number' => $invoiceNumber,
                        'total_amount' => $totalAmount,
                        'total_usd' => $totalUsd,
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
