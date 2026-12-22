<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Jobs\ProcessSupplierConnectionJob;
use App\Exports\SupplierCreditDaysImport;
use App\Exports\SupplierImport;
use App\Models\ExchangeRate;
use App\Models\Supplier;
use App\Models\SupplierConnection;
use App\Models\SupplierConnectionStatus;
use App\Models\User;
use App\Services\Email\GmailImapService;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class SupplierEmailCatalogService
{
    public function __construct(
        protected GmailImapService $imapService,
        protected SupplierQueryService $queryService,
    ) {
    }

    /**
     * Indica si existen credenciales IMAP configuradas en GeneralSetting del tenant o en config/mail_sync.
     */
    public function hasConfiguredCredentials(): bool
    {
        $settings = \App\Models\GeneralSetting::first();
        $email = trim((string) ($settings?->gmail_sync_email ?: config('mail_sync.email', '')));
        $rawPassword = $settings?->gmail_sync_password;
        $password = !empty($rawPassword)
            ? trim((string) $rawPassword)
            : trim((string) config('mail_sync.password', ''));

        return $email !== '' && $password !== '';
    }

    /**
     * Sincroniza el catálogo por correo para un proveedor específico o para todos los proveedores configurados.
     * Busca el último correo con Excel del proveedor, esté leído o no.
     */
    public function syncEmailCatalogs(bool $dryRun = false, ?Supplier $targetSupplier = null): array
    {
        @ini_set('memory_limit', '512M');

        $settings = \App\Models\GeneralSetting::first();
        
        $email = $settings?->gmail_sync_email ?: config('mail_sync.email');
        $rawPassword = $settings?->gmail_sync_password;
        if (!empty($rawPassword)) {
            try {
                $password = \App\Helpers\FtpCrypt::decrypt($rawPassword);
            } catch (\Throwable $e) {
                $password = $rawPassword;
            }
        } else {
            $password = config('mail_sync.password');
        }

        $host = $settings?->gmail_sync_host ?: config('mail_sync.host', 'imap.gmail.com');
        $port = (int) ($settings?->gmail_sync_port ?: config('mail_sync.port', 993));
        $folder = $settings?->gmail_sync_folder ?: config('mail_sync.folder', 'INBOX');
        $allowedExtensions = config('mail_sync.allowed_extensions', ['xlsx', 'xls', 'csv']);

        if (empty($email) || empty($password)) {
            throw new Exception("Las credenciales de Gmail no están configuradas en la sección de Sincronizaciones ni en el archivo .env.");
        }

        $this->imapService->connect($host, $port, $email, $password);
        $this->imapService->selectFolder($folder);

        $processed = [];
        $skipped = [];
        $errors = [];

        $latestExchangeRate = ExchangeRate::orderByDesc('created_at')
            ->where('currency_code', 'BS')
            ->first();
        $rate = $latestExchangeRate ? (float) $latestExchangeRate->rate : null;
        $systemUser = User::first();
        $userId = $systemUser?->id ?? 1;

        $hasCreditEmailCol = Schema::hasColumn('supplier_connections', 'credit_days_email');

        if ($targetSupplier) {
            if ($targetSupplier->is_active === false) {
                $skipped[] = [
                    'supplier_id' => $targetSupplier->id,
                    'supplier_name' => $targetSupplier->name,
                    'reason' => 'El proveedor se encuentra desactivado.',
                ];
                return ['processed' => [], 'skipped' => $skipped, 'errors' => []];
            }
            if ($targetSupplier->type && $targetSupplier->type !== \App\Enums\SupplierType::DROGUERIA && $targetSupplier->type !== 'drogueria') {
                $skipped[] = [
                    'supplier_id' => $targetSupplier->id,
                    'supplier_name' => $targetSupplier->name,
                    'reason' => 'El proveedor no es de tipo mercancía/droguería.',
                ];
                return ['processed' => [], 'skipped' => $skipped, 'errors' => []];
            }
            // Sincronizar proveedor específico
            $suppliersToProcess = [$targetSupplier];
        } else {
            // Sincronizar proveedores activos con conexión tipo file/email o con enlace de días de crédito por correo en FTP/API
            $suppliersToProcess = Supplier::where('is_active', true)
                ->where(function ($q) {
                    $q->where('type', 'drogueria')->orWhereNull('type');
                })
                ->whereHas('connections', function ($q) use ($hasCreditEmailCol) {
                    $q->where(function ($sub) {
                        $sub->whereIn('type', ['file', 'email'])
                            ->where(function ($sq) {
                                $sq->where('username', 'LIKE', '%@%')
                                   ->orWhere('host', 'LIKE', '%@%');
                            });
                    });

                    if ($hasCreditEmailCol) {
                        $q->orWhere(function ($sub) {
                            $sub->whereNotNull('credit_days_email')
                                ->where('credit_days_email', 'LIKE', '%@%')
                                ->whereNotNull('credit_days_col')
                                ->where('credit_days_col', '!=', '');
                        });
                    }
                })
                ->get();
        }

        foreach ($suppliersToProcess as $supplier) {
            // Verificar primero si tiene una conexión FTP/API con enlace exclusivo de días de crédito por correo
            $creditConn = $hasCreditEmailCol
                ? $supplier->connections()
                    ->whereIn('type', ['ftp', 'sftp', 'api', 'http', 'dronena_bot', 'drosymca_bot'])
                    ->whereNotNull('credit_days_email')
                    ->where('credit_days_email', 'LIKE', '%@%')
                    ->whereNotNull('credit_days_col')
                    ->where('credit_days_col', '!=', '')
                    ->first()
                : null;

            if ($creditConn) {
                try {
                    $this->processCreditDaysOnlyForSupplier(
                        supplier: $supplier,
                        connection: $creditConn,
                        allowedExtensions: $allowedExtensions,
                        dryRun: $dryRun,
                        processed: $processed,
                        skipped: $skipped
                    );
                } catch (\Throwable $e) {
                    $errors[] = [
                        'supplier_id' => $supplier->id,
                        'supplier_name' => $supplier->name,
                        'error' => $e->getMessage(),
                    ];
                    Log::error("❌ [GMAIL CREDIT DAYS SYNC] Error procesando proveedor {$supplier->name}: " . $e->getMessage());
                }
                continue;
            }

            $connection = $supplier->connections()
                ->whereIn('type', ['file', 'email'])
                ->orderByRaw("CASE WHEN type = 'file' THEN 0 ELSE 1 END")
                ->first()
                ?? $supplier->connections()->first();
            $supplierEmail = $this->extractSupplierEmail($connection);

            if (empty($supplierEmail)) {
                $skipped[] = [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'reason' => 'El proveedor no tiene conexión de tipo Archivo Excel con correo configurado.',
                ];
                continue;
            }

            if (!$connection || empty($connection->structure)) {
                $this->hydrateStructureFromMaster($supplier, $connection);
            }

            if (!$connection || empty($connection->structure)) {
                $errors[] = [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'error' => "El proveedor {$supplier->name} no tiene configurado el mapeo de columnas para archivos Excel.",
                ];
                continue;
            }

            try {
                // Buscar correos del remitente (estén leídos o no)
                $cleanEmail = trim($supplierEmail);
                $messages = $this->imapService->search("FROM \"{$cleanEmail}\"");

                if (empty($messages)) {
                    $skipped[] = [
                        'supplier_id' => $supplier->id,
                        'supplier_name' => $supplier->name,
                        'email' => $cleanEmail,
                        'reason' => "No se encontraron correos recibidos desde '{$cleanEmail}'.",
                    ];
                    continue;
                }

                // Ordenar del más reciente al más antiguo para encontrar los correos del día
                rsort($messages);

                $collectedEmails = [];
                $latestEmailDate = null;

                foreach ($messages as $msgNum) {
                    $emailData = $this->imapService->fetchMessage((int) $msgNum, $allowedExtensions);

                    if (!$emailData || empty($emailData['attachments'])) {
                        continue;
                    }

                    $currentDateOnly = null;
                    if (!empty($emailData['date'])) {
                        try {
                            $currentDateOnly = \Carbon\Carbon::parse($emailData['date'])->format('Y-m-d');
                        } catch (\Throwable $e) {
                            $currentDateOnly = null;
                        }
                    }

                    if ($latestEmailDate === null) {
                        $latestEmailDate = $currentDateOnly;
                    }

                    // Si ya establecimos la fecha más reciente y este correo es de un día anterior, detener búsqueda
                    if ($latestEmailDate !== null && $currentDateOnly !== null && $currentDateOnly !== $latestEmailDate) {
                        break;
                    }

                    $collectedEmails[] = $emailData;

                    // Si no tenemos fecha para comparar, recolectar hasta 3 correos recientes
                    if (count($collectedEmails) >= 5) {
                        break;
                    }
                }

                if (empty($collectedEmails)) {
                    $skipped[] = [
                        'supplier_id' => $supplier->id,
                        'supplier_name' => $supplier->name,
                        'email' => $cleanEmail,
                        'reason' => "Los correos recibidos de '{$cleanEmail}' no contienen archivos Excel compatibles (.xlsx, .xls, .csv).",
                    ];
                    continue;
                }

                $primaryStructure = $connection->structure ?? [];
                $secondaryStructure = (!empty($connection->secondary_structure) && is_array($connection->secondary_structure))
                    ? $connection->secondary_structure
                    : null;
                $tertiaryStructure = (!empty($connection->tertiary_structure) && is_array($connection->tertiary_structure))
                    ? $connection->tertiary_structure
                    : null;

                $structures = [
                    'primary' => $primaryStructure,
                    'secondary' => $secondaryStructure,
                    'tertiary' => $tertiaryStructure,
                ];

                // Recopilar todos los archivos adjuntos brutos de los correos recibidos
                $rawAttachments = [];
                foreach ($collectedEmails as $emailData) {
                    foreach ($emailData['attachments'] as $attachment) {
                        $rawAttachments[] = [
                            'filename' => $attachment['filename'],
                            'content' => $attachment['content'],
                            'subject' => $emailData['subject'] ?? '',
                            'from' => $emailData['from_email'],
                            'date' => $emailData['date'],
                        ];
                    }
                }

                // Resolver los formatos en lote asegurando que los archivos sin palabra clave tomen el formato sobrante (Formato 1)
                $resolvedFormats = $this->resolveBatchStructures($rawAttachments, $structures);

                $fileItems = [];
                foreach ($rawAttachments as $index => $item) {
                    $filename = $item['filename'];
                    $content = $item['content'];
                    $formatInfo = $resolvedFormats[$index];
                    $chosenMap = $formatInfo['structure'];
                    $formatName = $formatInfo['name'];

                    if ($dryRun) {
                        $processed[] = [
                            'dry_run' => true,
                            'supplier_id' => $supplier->id,
                            'supplier_name' => $supplier->name,
                            'filename' => $filename,
                            'size' => strlen($content),
                            'subject' => $item['subject'],
                            'from' => $item['from'],
                            'date' => $item['date'],
                            'format_used' => $formatName,
                        ];
                        continue;
                    }

                    // Guardar archivo en disco local con ruta relativa a temp/
                    $storagePath = 'temp/' . Str::slug($supplier->name) . '_' . date('Ymd_His') . '_' . $index . '_' . $filename;
                    Storage::disk('local')->put($storagePath, $content);

                    $fileItems[] = [
                        'path' => $storagePath,
                        'column_map' => $chosenMap,
                        'filename' => $filename,
                        'format_used' => $formatName,
                        'format_key' => $formatInfo['format_key'] ?? 'primary',
                        'subject' => $item['subject'],
                        'from' => $item['from'],
                        'date' => $item['date'],
                    ];
                }

                if ($dryRun) {
                    continue;
                }

                if (!empty($fileItems)) {
                    // Registrar estado único para el lote completo de catálogos
                    $status = SupplierConnectionStatus::create([
                        'supplier_id' => $supplier->id,
                        'user_id' => $userId,
                        'method' => 'email',
                        'status' => 'processing',
                        'message' => 'Procesando ' . count($fileItems) . ' archivo(s) de catálogo recibidos por correo...',
                    ]);

                    // Obtener la tasa oficial del día de los correos recibidos
                    $firstEmailDate = $collectedEmails[0]['date'] ?? null;
                    $emailRate = $this->getExchangeRateForDate($firstEmailDate) ?: $rate;

                    $allProducts = [];
                    $incomingFormats = [];

                    foreach ($fileItems as &$fItem) {
                        $singlePath = $fItem['path'];
                        $map = $fItem['column_map'];
                        $formatKey = $fItem['format_key'] ?? 'primary';

                        if (!Storage::disk('local')->exists($singlePath)) {
                            $fItem['products_count'] = 0;
                            continue;
                        }

                        $absolutePath = Storage::disk('local')->path($singlePath);

                        try {
                            $nameCol = !empty($map["name"]) ? (string)$map["name"] : 'B';
                            $startRow = !empty($map["start_row"]) ? (int)$map["start_row"] : 1;

                            $import = new SupplierImport(
                                supplierId: (int) $supplier->id,
                                startRow: $startRow,
                                codSupplierCol: !empty($map["cod_supplier"]) ? $map["cod_supplier"] : null,
                                nameCol: $nameCol,
                                barcodeCol: !empty($map["barcode_match"]) ? $map["barcode_match"] : null,
                                qtyCol: !empty($map["quantity"]) ? $map["quantity"] : null,
                                costBsCol: !empty($map["unit_cost"]) ? $map["unit_cost"] : null,
                                costUsdCol: !empty($map["unit_cost_usd"]) ? $map["unit_cost_usd"] : null,
                                activeIngredientCol: !empty($map["active_ingredient"]) ? $map["active_ingredient"] : null,
                                expirationCol: !empty($map["expiration"]) ? $map["expiration"] : null,
                                laboratoryCol: !empty($map["laboratory"]) ? $map["laboratory"] : null,
                                creditDaysCol: !empty($map["credit_days"]) ? $map["credit_days"] : null,
                                currencyCol: $emailRate ?? (!empty($map["currency"]) ? (float)$map["currency"] : null),
                                cost2Col: !empty($map["unit_cost_usd_with_discount"]) ? $map["unit_cost_usd_with_discount"] : null,
                            );

                            Excel::import($import, $absolutePath);

                            $rows = $import->getRows();
                            $fItem['products_count'] = $rows->count();

                            if ($rows->isNotEmpty()) {
                                $taggedRows = $rows->map(function (array $row) use ($formatKey) {
                                    $row['catalog_format'] = $formatKey;
                                    return $row;
                                })->toArray();
                                $allProducts = array_merge($allProducts, $taggedRows);
                                $incomingFormats[] = $formatKey;
                            }
                        } catch (\Throwable $e) {
                            $fItem['products_count'] = 0;
                            $fItem['error'] = $e->getMessage();
                            Log::error("Error importando archivo {$fItem['filename']}: " . $e->getMessage());
                        }

                        Storage::disk('local')->delete($singlePath);
                    }
                    unset($fItem);

                    if (empty($allProducts)) {
                        $skipped[] = [
                            'supplier_id' => $supplier->id,
                            'supplier_name' => $supplier->name,
                            'reason' => "No se pudieron extraer productos válidos de los archivos adjuntos. Se conserva el catálogo previo.",
                        ];
                        continue;
                    }

                    // Guardar todos los productos combinados reemplazando/archivando únicamente los formatos recibidos
                    $this->queryService->storeSupplierConnectionData(
                        $supplier,
                        [
                            'products' => $allProducts,
                            'invoices' => [],
                        ],
                        false,
                        array_values(array_unique($incomingFormats))
                    );

                    $this->queryService->addDiscountsToProducts($supplier);

                    \Illuminate\Support\Facades\DB::table('supplier_connections')
                        ->where('supplier_id', $supplier->id)
                        ->update(['last_connection' => now()->toDateString()]);

                    $totalCount = count($allProducts);

                    $status->update([
                        'status' => 'completed',
                        'message' => "Catálogo sincronizado exitosamente ({$totalCount} productos importados)",
                        'count_product' => $totalCount,
                        'count_invoice' => 0,
                    ]);

                    foreach ($fileItems as $fItem) {
                        $processed[] = [
                            'supplier_id' => $supplier->id,
                            'supplier_name' => $supplier->name,
                            'filename' => $fItem['filename'],
                            'storage_path' => $fItem['path'],
                            'status_id' => $status->id,
                            'subject' => $fItem['subject'],
                            'from' => $fItem['from'],
                            'date' => $fItem['date'],
                            'format_used' => $fItem['format_used'],
                            'products_count' => $fItem['products_count'] ?? 0,
                        ];
                    }
                }

            } catch (\Throwable $e) {
                $errors[] = [
                    'supplier_id' => $supplier->id,
                    'supplier_name' => $supplier->name,
                    'error' => $e->getMessage(),
                ];
                Log::error("❌ [GMAIL SYNC] Error procesando proveedor {$supplier->name}: " . $e->getMessage());
            }
        }

        $this->imapService->disconnect();

        return [
            'processed' => $processed,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * Extrae el correo electrónico configurado en la conexión del proveedor.
     */
    private function extractSupplierEmail(?SupplierConnection $connection): ?string
    {
        if (!$connection || !in_array($connection->type, ['file', 'email'])) {
            return null;
        }

        if (!empty($connection->username) && str_contains($connection->username, '@')) {
            return trim($connection->username);
        }

        if (!empty($connection->host) && str_contains($connection->host, '@')) {
            return trim($connection->host);
        }

        return null;
    }

    /**
     * Obtiene la tasa de cambio en Bs del BCV correspondiente a la fecha en que se recibió el correo.
     */
    private function getExchangeRateForDate(?string $rawDate): ?float
    {
        if (empty($rawDate)) {
            return null;
        }

        try {
            $parsedDate = \Carbon\Carbon::parse($rawDate)->format('Y-m-d');

            // Buscar la tasa del día o la inmediatamente anterior más cercana
            $rateRecord = ExchangeRate::where('currency_code', 'BS')
                ->whereDate('created_at', '<=', $parsedDate)
                ->orderByDesc('created_at')
                ->first();

            if ($rateRecord) {
                return (float) $rateRecord->rate;
            }
        } catch (\Throwable $e) {
            Log::warning("No se pudo parsear la fecha del correo '{$rawDate}' para buscar tasa de cambio: " . $e->getMessage());
        }

        return null;
    }

    /**
     * Resuelve los formatos correspondientes para todo el lote de archivos adjuntos en 2 fases.
     */
    private function resolveBatchStructures(array $rawAttachments, array $structures): array
    {
        $primary = $structures['primary'] ?? [];
        $secondary = $structures['secondary'] ?? null;
        $tertiary = $structures['tertiary'] ?? null;

        $results = array_fill(0, count($rawAttachments), null);
        $usedFormats = [
            'primary' => false,
            'secondary' => false,
            'tertiary' => false,
        ];

        // FASE 1: Asignación por coincidencia explícita de palabra clave (sin limitar a 1 archivo por formato)
        foreach ($rawAttachments as $i => $item) {
            $filename = $item['filename'];
            $subject = $item['subject'] ?? '';
            $targetText = strtoupper(Str::ascii($filename . ' ' . $subject));

            // 1.1 Coincidencia con Formato 3
            if (!empty($tertiary) && is_array($tertiary)) {
                $keywordTertiary = !empty($tertiary['file_keyword']) ? strtoupper(Str::ascii(trim((string) $tertiary['file_keyword']))) : null;
                if ($keywordTertiary && str_contains($targetText, $keywordTertiary)) {
                    $results[$i] = ['name' => 'Formato 3 (' . $keywordTertiary . ')', 'format_key' => 'tertiary', 'structure' => $tertiary];
                    $usedFormats['tertiary'] = true;
                    continue;
                }
                if (!$keywordTertiary && str_contains($targetText, 'GENIAL')) {
                    $results[$i] = ['name' => 'Formato 3 (GENIAL)', 'format_key' => 'tertiary', 'structure' => $tertiary];
                    $usedFormats['tertiary'] = true;
                    continue;
                }
            }

            // 1.2 Coincidencia con Formato 2
            if (!empty($secondary) && is_array($secondary)) {
                $keywordSecondary = !empty($secondary['file_keyword']) ? strtoupper(Str::ascii(trim((string) $secondary['file_keyword']))) : null;
                if ($keywordSecondary && str_contains($targetText, $keywordSecondary)) {
                    $results[$i] = ['name' => 'Formato 2 (' . $keywordSecondary . ')', 'format_key' => 'secondary', 'structure' => $secondary];
                    $usedFormats['secondary'] = true;
                    continue;
                }
            }

            // 1.3 Coincidencia con Formato 1
            if (!empty($primary) && is_array($primary)) {
                $keywordPrimary = !empty($primary['file_keyword']) ? strtoupper(Str::ascii(trim((string) $primary['file_keyword']))) : null;
                if ($keywordPrimary && str_contains($targetText, $keywordPrimary)) {
                    $results[$i] = ['name' => 'Formato 1 (' . $keywordPrimary . ')', 'format_key' => 'primary', 'structure' => $primary];
                    $usedFormats['primary'] = true;
                    continue;
                }
            }
        }

        // FASE 2: Asignación de los archivos restantes a los formatos no utilizados (sobrantes)
        foreach ($rawAttachments as $i => $item) {
            if ($results[$i] !== null) {
                continue;
            }

            // El archivo sobrante (sin palabra clave específica) toma prioritariamente el Formato 1 (Principal)
            if (!$usedFormats['primary']) {
                $results[$i] = ['name' => 'Formato 1 (Principal)', 'format_key' => 'primary', 'structure' => $primary];
                $usedFormats['primary'] = true;
            } elseif (!$usedFormats['secondary'] && !empty($secondary)) {
                $results[$i] = ['name' => 'Formato 2 (Secundario)', 'format_key' => 'secondary', 'structure' => $secondary];
                $usedFormats['secondary'] = true;
            } elseif (!$usedFormats['tertiary'] && !empty($tertiary)) {
                $results[$i] = ['name' => 'Formato 3 (Genial)', 'format_key' => 'tertiary', 'structure' => $tertiary];
                $usedFormats['tertiary'] = true;
            } else {
                $results[$i] = ['name' => 'Formato 1 (Principal)', 'format_key' => 'primary', 'structure' => $primary];
            }
        }

        return $results;
    }

    /**
     * Sincroniza únicamente los días de crédito desde el correo configurado en una conexión FTP/API.
     * Enlaza cada registro mediante el código del producto del proveedor (cod_supplier) sin alterar precios ni existencias.
     */
    public function syncCreditDaysFromEmailForSupplier(Supplier $supplier, ?SupplierConnection $connection = null): int
    {
        if (!Schema::hasColumn('supplier_connections', 'credit_days_email') || !Schema::hasColumn('product_suppliers', 'credit_days')) {
            return 0;
        }

        $creditConn = $connection;
        if (!$creditConn || empty($creditConn->credit_days_email) || empty($creditConn->credit_days_col)) {
            $creditConn = $supplier->connections()
                ->whereNotNull('credit_days_email')
                ->where('credit_days_email', 'LIKE', '%@%')
                ->whereNotNull('credit_days_col')
                ->where('credit_days_col', '!=', '')
                ->first();
        }

        if (!$creditConn || empty($creditConn->credit_days_email) || empty($creditConn->credit_days_col)) {
            return 0;
        }

        $settings = \App\Models\GeneralSetting::first();
        $email = $settings?->gmail_sync_email ?: config('mail_sync.email');
        $rawPassword = $settings?->gmail_sync_password;
        if (!empty($rawPassword)) {
            try {
                $password = \App\Helpers\FtpCrypt::decrypt($rawPassword);
            } catch (\Throwable) {
                $password = $rawPassword;
            }
        } else {
            $password = config('mail_sync.password');
        }

        if (empty($email) || empty($password)) {
            return 0;
        }

        $host = $settings?->gmail_sync_host ?: config('mail_sync.host', 'imap.gmail.com');
        $port = (int) ($settings?->gmail_sync_port ?: config('mail_sync.port', 993));
        $folder = $settings?->gmail_sync_folder ?: config('mail_sync.folder', 'INBOX');
        $allowedExtensions = config('mail_sync.allowed_extensions', ['xlsx', 'xls', 'csv']);

        $this->imapService->connect($host, $port, $email, $password);
        $this->imapService->selectFolder($folder);

        $processed = [];
        $skipped = [];

        try {
            return $this->processCreditDaysOnlyForSupplier(
                supplier: $supplier,
                connection: $creditConn,
                allowedExtensions: $allowedExtensions,
                dryRun: false,
                processed: $processed,
                skipped: $skipped
            );
        } finally {
            $this->imapService->disconnect();
        }
    }

    /**
     * Extrae únicamente la columna de días de crédito y el código del proveedor desde los adjuntos de Gmail
     * y actualiza los registros existentes en product_suppliers.
     */
    private function processCreditDaysOnlyForSupplier(
        Supplier $supplier,
        SupplierConnection $connection,
        array $allowedExtensions,
        bool $dryRun,
        array &$processed,
        array &$skipped
    ): int {
        $cleanEmail = trim((string) $connection->credit_days_email);
        $creditCol = trim((string) $connection->credit_days_col);
        $codCol = !empty($connection->credit_days_cod_col) ? trim((string) $connection->credit_days_cod_col) : null;

        if ($cleanEmail === '' || $creditCol === '') {
            return 0;
        }

        $messages = $this->imapService->search("FROM \"{$cleanEmail}\"");
        if (empty($messages)) {
            $skipped[] = [
                'supplier_id' => $supplier->id,
                'supplier_name' => $supplier->name,
                'email' => $cleanEmail,
                'reason' => "No se encontraron correos para días de crédito desde '{$cleanEmail}'.",
            ];
            return 0;
        }

        rsort($messages);

        $collectedEmails = [];
        $latestEmailDate = null;

        foreach ($messages as $msgNum) {
            $emailData = $this->imapService->fetchMessage((int) $msgNum, $allowedExtensions);
            if (!$emailData || empty($emailData['attachments'])) {
                continue;
            }

            $currentDateOnly = null;
            if (!empty($emailData['date'])) {
                try {
                    $currentDateOnly = \Carbon\Carbon::parse($emailData['date'])->format('Y-m-d');
                } catch (\Throwable) {
                    $currentDateOnly = null;
                }
            }

            if ($latestEmailDate === null) {
                $latestEmailDate = $currentDateOnly;
            }

            if ($latestEmailDate !== null && $currentDateOnly !== null && $currentDateOnly !== $latestEmailDate) {
                break;
            }

            $collectedEmails[] = $emailData;
            if (count($collectedEmails) >= 3) {
                break;
            }
        }

        if (empty($collectedEmails)) {
            $skipped[] = [
                'supplier_id' => $supplier->id,
                'supplier_name' => $supplier->name,
                'email' => $cleanEmail,
                'reason' => "Los correos de '{$cleanEmail}' no contienen adjuntos Excel compatibles.",
            ];
            return 0;
        }

        $combinedCreditMap = [];
        $attachmentIndex = 0;

        foreach ($collectedEmails as $emailData) {
            foreach ($emailData['attachments'] as $attachment) {
                $filename = $attachment['filename'];
                $content = $attachment['content'];

                if ($dryRun) {
                    $processed[] = [
                        'dry_run' => true,
                        'supplier_id' => $supplier->id,
                        'supplier_name' => $supplier->name,
                        'filename' => $filename,
                        'size' => strlen($content),
                        'subject' => $emailData['subject'] ?? '',
                        'from' => $emailData['from_email'] ?? $cleanEmail,
                        'date' => $emailData['date'] ?? '',
                        'format_used' => "Solo Días Crédito (Col {$creditCol})",
                    ];
                    continue;
                }

                $storagePath = 'temp/credit_' . Str::slug($supplier->name) . '_' . date('Ymd_His') . '_' . $attachmentIndex . '_' . $filename;
                $attachmentIndex++;
                Storage::disk('local')->put($storagePath, $content);
                $absolutePath = Storage::disk('local')->path($storagePath);

                try {
                    $creditImport = new SupplierCreditDaysImport(
                        codSupplierCol: $codCol,
                        creditDaysCol: $creditCol
                    );
                    Excel::import($creditImport, $absolutePath);

                    $fileMap = $creditImport->getCreditDaysMap();
                    if (!empty($fileMap)) {
                        $combinedCreditMap = array_replace($combinedCreditMap, $fileMap);
                    }

                    $processed[] = [
                        'supplier_id' => $supplier->id,
                        'supplier_name' => $supplier->name,
                        'filename' => $filename,
                        'subject' => $emailData['subject'] ?? '',
                        'from' => $emailData['from_email'] ?? $cleanEmail,
                        'date' => $emailData['date'] ?? '',
                        'format_used' => "Enlace Días Crédito (Col {$creditCol})",
                        'products_count' => count($fileMap),
                    ];
                } catch (\Throwable $e) {
                    Log::error("Error extrayendo días de crédito del archivo {$filename}: " . $e->getMessage());
                } finally {
                    Storage::disk('local')->delete($storagePath);
                }
            }
        }

        if ($dryRun || empty($combinedCreditMap)) {
            return 0;
        }

        return $this->queryService->applyCreditDaysMapToSupplierProducts($supplier, $combinedCreditMap);
    }

    /**
     * Intenta hidratar la estructura de mapeo Excel desde la base de datos Master si el tenant no la tiene.
     */
    protected function hydrateStructureFromMaster(Supplier $supplier, ?SupplierConnection &$connection): void
    {
        try {
            $masterConnection = 'master_catalog';
            if (!\Illuminate\Support\Facades\Schema::connection($masterConnection)->hasTable('suppliers')) {
                $masterConnection = config('tenancy.database.central_connection', 'mysql');
            }

            if (!\Illuminate\Support\Facades\Schema::connection($masterConnection)->hasTable('supplier_connections')) {
                return;
            }

            $masterSupplier = \Illuminate\Support\Facades\DB::connection($masterConnection)
                ->table('suppliers')
                ->where('id', $supplier->id)
                ->first();

            if (!$masterSupplier && !empty($supplier->rif)) {
                $masterSupplier = \Illuminate\Support\Facades\DB::connection($masterConnection)
                    ->table('suppliers')
                    ->where('rif', $supplier->rif)
                    ->first();
            }

            if (!$masterSupplier) {
                return;
            }

            $masterConn = \Illuminate\Support\Facades\DB::connection($masterConnection)
                ->table('supplier_connections')
                ->where('supplier_id', $masterSupplier->id)
                ->where('type', 'file')
                ->first();

            if (!$masterConn || empty($masterConn->structure)) {
                return;
            }

            $struct = json_decode((string) $masterConn->structure, true);
            $secStruct = !empty($masterConn->secondary_structure) ? json_decode((string) $masterConn->secondary_structure, true) : null;
            $tertStruct = !empty($masterConn->tertiary_structure) ? json_decode((string) $masterConn->tertiary_structure, true) : null;

            if ($connection) {
                $connection->update([
                    'structure' => $struct,
                    'secondary_structure' => $secStruct,
                    'tertiary_structure' => $tertStruct,
                    'has_header' => (bool) ($masterConn->has_header ?? false),
                ]);
                $connection->refresh();
            } else {
                $connection = $supplier->connections()->create([
                    'type' => 'file',
                    'host' => $supplier->name . ' (Excel)',
                    'structure' => $struct,
                    'secondary_structure' => $secStruct,
                    'tertiary_structure' => $tertStruct,
                    'has_header' => (bool) ($masterConn->has_header ?? false),
                    'pasv' => 0,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning("No se pudo hidratar la estructura del Master para el proveedor {$supplier->name}: " . $e->getMessage());
        }
    }
}

