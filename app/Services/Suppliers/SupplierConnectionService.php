<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Models\ExchangeRate;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSupplier;
use App\Models\SupplierConnection;
use App\Helpers\FtpCrypt;
use Exception;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Artisan;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Socket\Connector;
use React\EventLoop\Loop;
use GuzzleHttp\Psr7\Request;

class SupplierConnectionService
{
    public function fetchData(SupplierConnection $connection)
    {
        $this->resolveEffectiveConnection($connection);

        switch ($connection->type) {
            case "ftp":
                return $this->fetchFromFtp($connection);
            case "sftp":
                return $this->fetchFromSftp($connection);
            case "http":
            case "api":
                return $this->fetchFromHttp($connection);
            case "file":
            case "email":
                $emailService = app(\App\Services\Suppliers\SupplierEmailCatalogService::class);
                if ($emailService->hasConfiguredCredentials()) {
                    $syncResult = $emailService->syncEmailCatalogs(false, $connection->supplier);
                    if (!empty($syncResult['processed'])) {
                        $totalProducts = array_sum(array_map(
                            fn ($p) => (int) ($p['products_count'] ?? 0),
                            $syncResult['processed']
                        ));

                        return [
                            'already_synced' => true,
                            'synced_products_count' => $totalProducts,
                            'products' => [],
                            'invoices' => [],
                            'message' => "Catálogo recibido por correo procesado correctamente ({$totalProducts} productos).",
                        ];
                    }
                    $errMsg = $syncResult['errors'][0]['error'] ?? ($syncResult['skipped'][0]['reason'] ?? "No se encontraron correos con catálogo Excel para este proveedor en la bandeja de entrada.");
                    throw new Exception($errMsg);
                }
                throw new Exception("No hay una cuenta Gmail IMAP configurada en Configuración > Sincronizaciones para leer correos automáticamente. Configúrala allí o sube el archivo Excel manualmente.");
            default:
                throw new Exception("Tipo de conexión no soportado: {$connection->type}");
        }
    }

    public function fetchFromFtp(SupplierConnection $connection)
    {
        $this->resolveEffectiveConnection($connection);

        $host = trim((string) ($connection->host ?? ''));
        // Limpiar protocolos (https://, http://, ftp://, ftps://) y barras finales si fueron ingresados en la URL
        $host = preg_replace('#^(https?|ftps?)://#i', '', $host);
        $host = explode('/', $host)[0];
        $host = explode(':', $host)[0];
        $host = trim($host);

        $port = (int) ($connection->port ?: 21);
        $user = (string) ($connection->username ?? '');
        $pass = (string) FtpCrypt::decrypt($connection->password ?? '');

        if ($host === '') {
            throw new Exception("Falta el host de FTP para la conexión.");
        }

        if (trim($user) === '' || trim($pass) === '') {
            throw new Exception("Faltan el usuario o la contraseña de FTP para la conexión. Por favor edite el proveedor para agregar las credenciales.");
        }

        // 1. Intento inicial de conexión (plano)
        $ftp = @ftp_connect($host, $port, 15);
        $isSsl = false;

        // 2. Si falla la conexión inicial plana, probar SSL/TLS
        if ($ftp === false) {
            try {
                $ftp = @ftp_ssl_connect($host, $port, 20);
                if ($ftp !== false) {
                    $isSsl = true;
                }
            } catch (\Throwable $e) {
                Log::warning("Fallo intento ftp_ssl_connect hacia {$host}:{$port} - " . $e->getMessage());
            }
        }

        // 3. Si ambos fallaron, hacer un último reintento plano con 20s
        if ($ftp === false) {
            $ftp = @ftp_connect($host, $port, 20);
        }

        if ($ftp === false) {
            Log::error("Fallo definitivo de conexión FTP hacia {$host}:{$port}");
            throw new Exception("No se pudo conectar al servidor FTP {$host}:{$port}. El servidor no respondió a tiempo o no está disponible.");
        }

        $login = @ftp_login($ftp, $user, $pass);
        if ($login === false && !$isSsl) {
            Log::warning("Fallo ftp_login inicial para {$user}@{$host}, intentando SSL...");
            @ftp_close($ftp);

            // Reintento seguro con SSL
            $sslSuccess = false;
            try {
                $sslFtp = @ftp_ssl_connect($host, $port, 20);
                if ($sslFtp !== false) {
                    $sslLogin = @ftp_login($sslFtp, $user, $pass);
                    if ($sslLogin !== false) {
                        $ftp = $sslFtp;
                        $login = true;
                        $sslSuccess = true;
                    } else {
                        @ftp_close($sslFtp);
                    }
                }
            } catch (\Throwable $e) {
                Log::warning("El servidor FTP {$host} no admite conexiones SSL/TLS: " . $e->getMessage());
            }

            if (!$sslSuccess) {
                throw new Exception("No se pudo iniciar sesión en el servidor FTP {$host}. Verifique que el usuario '{$user}' y la contraseña sean correctos.");
            }
        } elseif ($login === false && $isSsl) {
            @ftp_close($ftp);
            throw new Exception("No se pudo iniciar sesión en el servidor FTP {$host} mediante SSL. Verifique el usuario y contraseña.");
        }

        $isContinental = str_contains(strtolower($connection->host ?? ''), '186.167.68.54')
            || str_contains(strtolower($connection->supplier?->name ?? ''), 'contin')
            || (int)$connection->supplier_id === 1032;

        if ($isContinental) {
            $connection->pasv = 1;
            $connection->has_header = 0;
        }

        ftp_pasv($ftp, (bool)$connection->pasv); // Modo pasivo

        // Productos
        $tempFile = tempnam(sys_get_temp_dir(), "ftp_");

        $remotePath = trim((string) ($connection->path ?? ''));

        if ($remotePath === '' || $remotePath === '/') {
            // Listar todos los archivos en la raíz
            $files = @ftp_nlist($ftp, '/');

            if ($files === false) {
                Log::warning("Initial ftp_nlist failed for supplier {$connection->supplier_id}. Toggling PASV mode and retrying...");
                ftp_pasv($ftp, !$connection->pasv);
                $files = @ftp_nlist($ftp, '/');
            }

            if (!is_array($files)) {
                throw new Exception("No se pudo listar el directorio raíz del servidor FTP (verifique la ruta configurada en la conexión).");
            }

            $isDromega = str_contains(strtolower($connection->host ?? ''), 'dromega')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'dromega')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'drogueria mega')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'droguería mega')
                || in_array((int) $connection->supplier_id, [9, 15, 38, 1005], true);
            $clientCode = trim((string) ($connection->client_code ?? ''));

            $inventoryFiles = array_filter($files, function ($file) {
                $name = strtolower(basename((string) $file));
                return str_starts_with($name, 'inventario') && str_ends_with($name, '.txt');
            });

            // Ordenar por nombre (asumiendo que el nombre incluye fecha/hora)
            usort($inventoryFiles, function ($a, $b) {
                return strcmp((string) $b, (string) $a); // orden descendente
            });

            $latestFile = $inventoryFiles[0] ?? null;

            // Respaldo para DROMEGA cuando el usuario FTP difiere del código de cliente o el archivo está en subcarpeta
            if ((!is_string($latestFile) || trim($latestFile) === '') && $isDromega) {
                $fallbackDirs = [];
                if ($clientCode !== '') {
                    $fallbackDirs[] = '/' . $clientCode;
                    $fallbackDirs[] = '/' . $clientCode . '/Existencia';
                    $fallbackDirs[] = '/Existencia/' . $clientCode;
                }
                $fallbackDirs[] = '/Existencia';

                foreach ($fallbackDirs as $dir) {
                    $dirFiles = @ftp_nlist($ftp, $dir);
                    if (!is_array($dirFiles) || empty($dirFiles)) {
                        continue;
                    }
                    $dirInventoryFiles = array_filter($dirFiles, function ($file) {
                        $name = strtolower(basename((string) $file));
                        return str_starts_with($name, 'inventario') && str_ends_with($name, '.txt');
                    });
                    if (!empty($dirInventoryFiles)) {
                        usort($dirInventoryFiles, function ($a, $b) {
                            return strcmp((string) $b, (string) $a);
                        });
                        $candidate = (string) $dirInventoryFiles[0];
                        $latestFile = str_starts_with($candidate, '/')
                            ? $candidate
                            : rtrim($dir, '/') . '/' . basename($candidate);
                        break;
                    }
                }
            }

            if (!is_string($latestFile) || trim($latestFile) === '') {
                $hint = $isDromega
                    ? ' Si tu usuario FTP es diferente al código de cliente, configura el campo "Código de Cliente Dromega" en la conexión del proveedor.'
                    : '';
                throw new Exception("No se encontró archivo de inventario en la raíz del FTP." . $hint);
            }

            if (@ftp_get($ftp, $tempFile, $latestFile, FTP_BINARY)) {
                $content = file_get_contents($tempFile);
                $content_encoded = mb_convert_encoding($content, "UTF-8", "ISO-8859-1"); // Convierte a UTF-8 para devolver los resultados como JSON correctamente
                $productData = $this->parseDynamicContent($content_encoded, $connection);
            } else {
                $lastError = error_get_last();
                Log::error("Fallo ftp_get para archivo: {$latestFile}", ['error' => $lastError['message'] ?? 'Unknown error']);
                throw new Exception("No se pudo guardar los productos");
            }
        } else {
            if (@ftp_get($ftp, $tempFile, $remotePath, FTP_BINARY)) {
                $content = file_get_contents($tempFile);
                $content_encoded = mb_convert_encoding($content, "UTF-8", "ISO-8859-1"); // Convierte a UTF-8 para devolver los resultados como JSON correctamente
                $productData = $this->parseDynamicContent($content_encoded, $connection);
            } else {
                $lastError = error_get_last();
                Log::error("Fallo ftp_get para ruta: {$remotePath}", ['error' => $lastError['message'] ?? 'Unknown error']);
                throw new Exception("No se pudo guardar los productos");
            }
        }

        // Facturas (si tiene ruta definida)
        $invoiceResults = [];
        $seenInvoiceNumbers = [];

        if (!empty($connection->invoice_path)) {
            $files = @ftp_nlist($ftp, $connection->invoice_path);

            if ($files === false) {
                Log::warning("Initial invoice ftp_nlist failed for supplier {$connection->supplier_id}. Toggling PASV mode and retrying...");
                ftp_pasv($ftp, !$connection->pasv);
                $files = @ftp_nlist($ftp, $connection->invoice_path);
            }

            if ($files === false) {
                Log::warning("Failed to list invoices for supplier {$connection->supplier_id} even after PASV toggle.");
                $files = []; // Treat as empty if we can't look inside, or throw? The previous code just assumed it worked or returned warning. Let's return empty to avoid full crash if products worked.
            }
            $filter = $connection->invoice_structure['filter'] ?? null;

            $startsWith = $filter['starts_with'] ?? '';
            $endsWith = $filter['ends_with'] ?? '.txt';
            $files = array_filter($files, function ($file) use ($startsWith, $endsWith) {
                $name = basename($file);
                $lowerName = strtolower($name);
                $lowerStart = strtolower($startsWith);
                $lowerEnd = strtolower($endsWith);

                $startsOk = empty($startsWith) || str_starts_with($lowerName, $lowerStart) || str_starts_with($lowerName, 'f') || preg_match('/^\d+/', $name);
                $endsOk = empty($endsWith) || str_ends_with($lowerName, '.txt') || str_ends_with($lowerName, '.fact') || str_ends_with($lowerName, $lowerEnd);
                return $startsOk && $endsOk;
            });

            // Optimización: Cargar todas las facturas y controles ya registrados en base de datos para no descargarlas repetidamente por FTP
            // Si una factura está en estado pendiente y NO tiene renglones (0 detalles) o tiene renglones sin lote, permitir descargarla para insertar/actualizar sus productos
            $existingInvoicesData = \App\Models\Invoice::where('supplier_id', $connection->supplier_id)
                ->withCount([
                    'details as total_details_count',
                    'details as missing_lots_count' => function ($q) {
                        $q->whereNull('lot_number')->orWhere('lot_number', '')->orWhere('lot_number', 'Sin Lote');
                    }
                ])
                ->get(['id', 'invoice_number', 'control_number', 'status', 'status_payment']);

            $existingInvoicesMap = [];
            foreach ($existingInvoicesData as $inv) {
                // Si la factura no está finalizada/aprobada y (no tiene renglones o tiene renglones sin lote), NO excluirla para permitir descargar su archivo FTP
                if (!in_array($inv->status, ['approved', 'completed', 'paid', 'ordered', 'received'])) {
                    if ($inv->total_details_count === 0 || $inv->missing_lots_count > 0) {
                        continue;
                    }
                }

                $rawNum = strtoupper(trim((string)$inv->invoice_number));
                if (!empty($rawNum)) {
                    $existingInvoicesMap[$rawNum] = true;
                    $cleanDigits = preg_replace('/\D/', '', $rawNum);
                    $cleanNoZeroes = ltrim($cleanDigits ?: $rawNum, '0');
                    if (!empty($cleanDigits)) {
                        $existingInvoicesMap[$cleanDigits] = true;
                    }
                    if (!empty($cleanNoZeroes)) {
                        $existingInvoicesMap[$cleanNoZeroes] = true;
                        $existingInvoicesMap['F' . $cleanNoZeroes] = true;
                        $existingInvoicesMap['FC' . $cleanNoZeroes] = true;
                        $existingInvoicesMap['FA' . $cleanNoZeroes] = true;
                        $existingInvoicesMap['F' . str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                        $existingInvoicesMap['FC' . str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                        $existingInvoicesMap['FA' . str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                        $existingInvoicesMap[str_pad($cleanNoZeroes, 8, '0', STR_PAD_LEFT)] = true;
                    }
                    $stripped = ltrim($rawNum, 'ABFCD-');
                    $strippedNoZeroes = ltrim($stripped, '0');
                    $existingInvoicesMap[$stripped] = true;
                    if (!empty($strippedNoZeroes)) {
                        $existingInvoicesMap[$strippedNoZeroes] = true;
                    }
                }
            }

            // Filtrar archivos cuya factura ya esté registrada en BD por nombre de archivo o núcleo numérico
            $filesToProcess = [];
            foreach ($files as $filePath) {
                if (!str_ends_with(strtolower($filePath), ".txt") && !str_ends_with(strtolower($filePath), ".fact")) {
                    continue;
                }
                $filename = pathinfo($filePath, PATHINFO_FILENAME);
                $cleanFilename = strtoupper(trim($filename));
                $cleanFilenameNoPrefix = strtoupper(ltrim($cleanFilename, 'ABFCD'));
                $cleanFilenameNoZeroes = strtoupper(ltrim($cleanFilenameNoPrefix, '0'));
                $digitsOnly = preg_replace('/\D/', '', $cleanFilename);
                $digitsNoZeroes = ltrim($digitsOnly ?: $cleanFilename, '0');

                if (
                    isset($existingInvoicesMap[$cleanFilename]) || 
                    isset($existingInvoicesMap[$cleanFilenameNoPrefix]) ||
                    (!empty($cleanFilenameNoZeroes) && isset($existingInvoicesMap[$cleanFilenameNoZeroes])) ||
                    (!empty($digitsOnly) && isset($existingInvoicesMap[$digitsOnly])) ||
                    (!empty($digitsNoZeroes) && isset($existingInvoicesMap[$digitsNoZeroes]))
                ) {
                    // Ya está en BD, saltar descarga FTP
                    continue;
                }

                $filesToProcess[] = $filePath;
            }

            Log::info("📡 [FTP FACTURAS] Proveedor {$connection->supplier_id}: Total archivos remotos: " . count($files) . ", Nuevos a descargar: " . count($filesToProcess));

            foreach ($filesToProcess as $filePath) {
                $tempInvoice = tempnam(sys_get_temp_dir(), "inv_");

                // Normalizar ruta remota: si ftp_nlist devolvió solo el nombre del archivo, anteponer invoice_path
                $remoteInvoiceFile = $filePath;
                if (!str_contains($remoteInvoiceFile, '/')) {
                    $remoteInvoiceFile = rtrim($connection->invoice_path, '/') . '/' . $filePath;
                }

                if (@ftp_get($ftp, $tempInvoice, $remoteInvoiceFile, FTP_BINARY) || @ftp_get($ftp, $tempInvoice, $filePath, FTP_BINARY)) {
                    $filename = pathinfo($filePath, PATHINFO_FILENAME);
                    $invoiceContent = file_get_contents($tempInvoice);
                    $isVitalClinic = str_contains(strtolower($connection->host ?? ''), 'vitalclinic')
                        || str_contains(strtolower($connection->supplier?->name ?? ''), 'vitalclinic')
                        || in_array($connection->supplier_id, [15, 1009]);
                    $parsed = $this->invoiceTxtParser($invoiceContent, $connection, $seenInvoiceNumbers, $isVitalClinic ? $filename : null);

                    if (!empty($parsed)) {
                        if (isset($parsed['header'])) {
                            $invoiceResults[] = $parsed;
                        } else {
                            foreach ($parsed as $singleInv) {
                                if (!empty($singleInv['header'])) {
                                    $invoiceResults[] = $singleInv;
                                }
                            }
                        }
                    }
                    @unlink($tempInvoice);
                }
            }
        }

        if ($ftp !== false) {
            try {
                @ftp_close($ftp);
            } catch (\Throwable $e) {
                // Silenciar eof inesperado de OpenSSL al cerrar socket
            }
        }

        return [
            "products" => $productData ?? [],
            "invoices" => $invoiceResults,
        ];
    }

    public function fetchFromSftp(SupplierConnection $connection)
    {
        return [];
    }

    public function fetchFromHttp(SupplierConnection $connection)
    {
        $this->resolveEffectiveConnection($connection);

        try {
            $connector = new Connector(['timeout' => 1800]);
            $client = (new Browser($connector))->withTimeout(1800.0);

            $isCristmedicals = str_contains(strtolower($connection->host ?? ''), 'cristmedicals')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'crist')
                || in_array($connection->supplier_id, [3, 21, 1002]);

            $isDrosymca = str_contains(strtolower($connection->host ?? ''), 'drosymca')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'drosymca')
                || (int)$connection->supplier_id === 1006;

            $isDronenaApi = str_contains(strtolower($connection->host ?? ''), 'dronena')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'dronena')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'nena');

            if ($isDronenaApi) {
                $dronenaApi = app(\App\Contracts\Suppliers\DronenaApiServiceInterface::class);
                $syncResult = $dronenaApi->syncCatalogAndInvoices($connection);
                Log::info('Dronena sincronizado via API REST oficial', [
                    'supplier_id' => $connection->supplier_id,
                    'products_count' => count($syncResult['products'] ?? []),
                    'invoices_count' => count($syncResult['invoices'] ?? []),
                ]);

                return $syncResult;
            }

            if ($isDrosymca) {
                try {
                    $rawPass = (string) $connection->password;
                    $decryptedPass = $rawPass;
                    try {
                        $decryptedPass = FtpCrypt::decrypt($rawPass);
                    } catch (\Throwable $e) {
                        $decryptedPass = $rawPass;
                    }
                    if (empty($decryptedPass)) {
                        $decryptedPass = $rawPass;
                    }

                    $scraper = app(\App\Contracts\Suppliers\DrosymcaScraperServiceInterface::class);
                    $syncResult = $scraper->syncInvoices($connection->username, $decryptedPass, (int)$connection->supplier_id);
                    Log::info("Drosymca sincronizado via Scraper Bot", ['result' => $syncResult]);
                    return [
                        "products" => [],
                        "invoices" => $syncResult['invoices'] ?? [],
                    ];
                } catch (\Throwable $e) {
                    Log::warning("No se pudo sincronizar Drosymca via bot web: " . $e->getMessage());
                    return [
                        "products" => [],
                        "invoices" => [],
                    ];
                }
            }

            $token = null;
            if (!empty($connection->username) && !empty($connection->password) && !$isCristmedicals) {
                $rawPass = (string) $connection->password;
                $decryptedPass = $rawPass;
                try {
                    $decryptedPass = FtpCrypt::decrypt($rawPass);
                } catch (\Throwable $e) {
                    $decryptedPass = $rawPass;
                }
                if (empty($decryptedPass)) {
                    $decryptedPass = $rawPass;
                }

                $authPayloadDef = $this->buildPayload($connection, 'auth') ?? $this->buildPayload($connection, 'login');
                $loginUrl = $authPayloadDef['url'] ?? $connection->host;
                $loginBody = $authPayloadDef['payload'] ?? [
                    "Usuario" => $connection->username,
                    "Clave" => $decryptedPass,
                ];

                $loginResponse = Http::withoutVerifying()->timeout(30)->post($loginUrl, $loginBody);
                $loginData = $loginResponse->json();
                $token = $loginData["token"] ?? ($loginData["Token"] ?? null);
                if (empty($token)) {
                    $apiMsg = $loginData["message"] ?? ($loginData["Message"] ?? "Respuesta sin token de acceso");
                    Log::error("Fallo de autenticación API para proveedor {$connection->supplier_id}", [
                        'host' => $loginUrl,
                        'username' => $connection->username,
                        'status' => $loginResponse->status(),
                        'api_message' => $apiMsg,
                        'body' => substr($loginResponse->body(), 0, 500),
                    ]);
                    throw new Exception("Fallo de autenticación en {$loginUrl}: {$apiMsg}. Verifique el usuario y la contraseña en la configuración de la conexión.");
                }
            } elseif (!empty($connection->password)) {
                try {
                    $token = FtpCrypt::decrypt($connection->password);
                } catch (\Throwable $e) {
                    $token = $connection->password;
                }
            }

            // Fallback si el token fue colocado en el campo de usuario o token de cliente
            if (empty($token) && !empty($connection->username) && strlen(trim($connection->username)) > 25) {
                $token = trim($connection->username);
            }

            // Productos
            $payloadDef = $this->buildPayload($connection, 'productos');
            $productData = [];

            // Determinar URL de productos: desde payloadDef o construida desde host + path
            $url = $payloadDef['url'] ?? null;
            if (!$url && !empty($connection->path) && (str_starts_with($connection->path, 'http://') || str_starts_with($connection->path, 'https://'))) {
                $url = $connection->path;
            } elseif (!$url && !empty($connection->host)) {
                $base = rtrim($connection->host, '/');
                $path = ltrim($connection->path ?? '', '/');
                if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                    $url = $path;
                } else {
                    $url = !empty($path) ? "{$base}/{$path}" : $base;
                }
            } elseif (!$url && !empty($connection->path)) {
                $url = $connection->path;
            }

            if (!empty($url)) {
                if ($isCristmedicals) {
                    $coCli = !empty($connection->username) ? trim($connection->username) : ($connection->structure['co_cli'] ?? null);
                    if ($coCli && str_starts_with(strtoupper($coCli), 'FRA')) {
                        $coCli = 'FAR' . substr($coCli, 3);
                    }
                    if (!empty($coCli) && !str_contains($url, 'co_cli=')) {
                        $url .= (str_contains($url, '?') ? '&' : '?') . 'co_cli=' . urlencode($coCli);
                    }
                }
                $requestData = isset($payloadDef['payload']) ? $payloadDef['payload'] : (isset($payloadDef['url']) ? [] : ($payloadDef ?? []));
                $method = $payloadDef['method'] ?? 'get';

                $allProducts = [];
                $currentUrl = $url;
                
                while ($currentUrl) {
                    $productResponse = $this->fetchFromAPI($token, $requestData, $client, $currentUrl, $method);
                    
                    Log::info("📡 [API PRODUCTOS] Respuesta de {$currentUrl}", [
                        'type' => gettype($productResponse),
                        'keys' => is_array($productResponse) ? array_keys($productResponse) : [],
                        'count' => is_countable($productResponse) ? count($productResponse) : 0,
                    ]);
                    
                    // Detectar si los productos vienen en una clave específica
                    $pageData = $productResponse;
                    $nextPageUrl = null;
                    
                    if (isset($productResponse['articulos']) && is_array($productResponse['articulos'])) {
                        if (isset($productResponse['articulos']['data'])) {
                            // Estructura paginada (Laravel standard)
                            $pageData = $productResponse['articulos']['data'];
                            $nextPageUrl = $productResponse['articulos']['next_page_url'] ?? null;
                        } else {
                            $pageData = $productResponse['articulos'];
                        }
                    } elseif (isset($productResponse['productos']) && is_array($productResponse['productos'])) {
                        $pageData = $productResponse['productos'];
                    } elseif (isset($productResponse['items']) && is_array($productResponse['items'])) {
                        $pageData = $productResponse['items'];
                    } elseif (isset($productResponse['data']) && is_array($productResponse['data'])) {
                         $pageData = $productResponse['data'];
                         $nextPageUrl = $productResponse['next_page_url'] ?? null;
                    } elseif (isset($productResponse['results']) && is_array($productResponse['results'])) {
                        $pageData = $productResponse['results'];
                    }

                    if (is_array($pageData)) {
                        $allProducts = array_merge($allProducts, $pageData);
                    } else {
                        // Si no es un array, probablemente es un error o el fin
                        break;
                    }
                    
                    $currentUrl = $nextPageUrl;
                    
                    // Si no hay paginación detectada, romper el bucle después de la primera pasada
                    if (!$nextPageUrl) break;
                }

                Log::info("📡 [API PRODUCTOS] Total productos recopilados: " . count($allProducts));
                $productCsvString = $this->convertJsonArrayToCsvString($allProducts);
                $productData = $this->parseDynamicContent($productCsvString, $connection);
                Log::info("📡 [API PRODUCTOS] Total productos parseados: " . count($productData ?? []));
            }

            // Facturas (si tiene ruta definida)
            $invoiceResults = [];
            if (!empty($connection->invoice_path)) {
                $seenInvoiceNumbers = [];

                $payloadInvoice = $this->buildPayload($connection, 'facturas');
                $invoiceUrl = $payloadInvoice['url'] ?? null;
                if (!$invoiceUrl && !empty($connection->invoice_path) && (str_starts_with($connection->invoice_path, 'http://') || str_starts_with($connection->invoice_path, 'https://'))) {
                    $invoiceUrl = $connection->invoice_path;
                } elseif (!$invoiceUrl && !empty($connection->host)) {
                    $base = rtrim($connection->host, '/');
                    $path = ltrim($connection->invoice_path, '/');
                    if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                        $invoiceUrl = $path;
                    } else {
                        $invoiceUrl = !empty($path) ? "{$base}/{$path}" : $base;
                    }
                } elseif (!$invoiceUrl) {
                    $invoiceUrl = $connection->invoice_path;
                }

                if ($isCristmedicals && !empty($invoiceUrl)) {
                    $coCli = !empty($connection->username) ? trim($connection->username) : ($connection->structure['co_cli'] ?? null);
                    if ($coCli && str_starts_with(strtoupper($coCli), 'FRA')) {
                        $coCli = 'FAR' . substr($coCli, 3);
                    }
                    if (!empty($coCli) && !str_contains($invoiceUrl, 'co_cli=')) {
                        $invoiceUrl .= (str_contains($invoiceUrl, '?') ? '&' : '?') . 'co_cli=' . urlencode($coCli);
                    }
                }

                $requestDataInv = isset($payloadInvoice['payload']) ? $payloadInvoice['payload'] : (isset($payloadInvoice['url']) ? [] : ($payloadInvoice ?? []));
                $invMethod = $payloadInvoice['method'] ?? 'get';
                
                Log::info("🔎 [FACTURAS] buildPayload result", ['payloadInvoice' => $payloadInvoice, 'invoiceUrl' => $invoiceUrl, 'method' => $invMethod]);
                $invoiceResponse = $this->fetchFromAPI($token, $requestDataInv, $client, $invoiceUrl, $invMethod);
                Log::info("🔎 [FACTURAS] fetchFromAPI result", ['count' => is_countable($invoiceResponse) ? count($invoiceResponse) : 0]);

                // Detectar si las facturas vienen en una clave específica (ej: 'facturas', 'estadoCuenta', 'documentos')
                $invoicesRaw = $invoiceResponse;
                if (isset($invoiceResponse['estadoCuenta']) && is_array($invoiceResponse['estadoCuenta'])) {
                    $invoicesRaw = $invoiceResponse['estadoCuenta'];
                } elseif (isset($invoiceResponse['documentos']) && is_array($invoiceResponse['documentos'])) {
                    $invoicesRaw = $invoiceResponse['documentos'];
                } elseif (isset($invoiceResponse['facturas']) && is_array($invoiceResponse['facturas'])) {
                    $invoicesRaw = $invoiceResponse['facturas'];
                }

                foreach ($invoicesRaw as $invoice) {
                    $cod_invoice = $invoice['fact_num'] ?? $invoice['InvoiceCode'] ?? $invoice['numDoc'] ?? null;

                    if (!$cod_invoice || in_array($cod_invoice, $seenInvoiceNumbers)) {
                        Log::warning("Factura ignorada (sin código o duplicada en este lote)", ['cod_invoice' => $cod_invoice]);
                        continue;
                    }

                    // Si la factura ya trae los artículos (caso Cristmedicals y otros)
                    if (isset($invoice['articulos']) && is_array($invoice['articulos'])) {
                        $parsed = $this->parseNestedInvoice($invoice, $connection);
                        if (!empty($parsed)) {
                            $invoiceResults[] = $parsed;
                            $seenInvoiceNumbers[] = $cod_invoice;
                        } else {
                            Log::error("Fallo al parsear factura anidada", ['cod_invoice' => $cod_invoice]);
                        }
                        continue;
                    }

                    $payloadInvoiceDetails = $this->buildPayload($connection, 'factura_detalle', $cod_invoice);
                    $invoiceDetailsResponse = $this->fetchFromAPI($token, [], $client, $payloadInvoiceDetails['url'], 'get');

                    $detailsArray = $invoiceDetailsResponse;
                    if (isset($invoiceDetailsResponse['detalles']) && is_array($invoiceDetailsResponse['detalles'])) {
                        $detailsArray = $invoiceDetailsResponse['detalles'];
                    } elseif (isset($invoiceDetailsResponse['articulos']) && is_array($invoiceDetailsResponse['articulos'])) {
                        $detailsArray = $invoiceDetailsResponse['articulos'];
                    } elseif (isset($invoiceDetailsResponse['items']) && is_array($invoiceDetailsResponse['items'])) {
                        $detailsArray = $invoiceDetailsResponse['items'];
                    }

                    if (!is_array($detailsArray) || empty($detailsArray)) {
                        continue;
                    }

                    $flatData = [];

                    foreach ($detailsArray as $detail) {
                        if (!is_array($detail)) {
                            continue;
                        }
                        // Prefijar claves del encabezado
                        $prefixedHeader = [];
                        foreach ($invoice as $key => $value) {
                            if (!is_array($value)) {
                                $prefixedHeader["header_$key"] = $value;
                            }
                        }

                        // Prefijar claves del detalle
                        $prefixedDetail = [];
                        foreach ($detail as $key => $value) {
                            if (!is_array($value)) {
                                $prefixedDetail["detail_$key"] = $value;
                            }
                        }

                        // Combinar sin colisión
                        $flatRow = array_merge($prefixedHeader, $prefixedDetail);
                        $flatData[] = $flatRow;
                    }

                    $invoiceCsvString = $this->convertJsonArrayToCsvString($flatData);
                    $parsed = $this->invoiceTxtParser($invoiceCsvString, $connection, $seenInvoiceNumbers);

                    if (!empty($parsed)) {
                        if (isset($parsed['header'])) {
                            $invoiceResults[] = $parsed;
                        } else {
                            foreach ($parsed as $singleInv) {
                                if (!empty($singleInv['header'])) {
                                    $invoiceResults[] = $singleInv;
                                }
                            }
                        }
                    }
                }
            }

            return [
                "products" => $productData ?? [],
                "invoices" => $invoiceResults ?? [],
            ];
        } catch (\Exception $e) {
            Log::alert("Supplier connection service error for supplier {$connection->supplier_id}");
            Log::error($e);
            throw $e;
        }
    }

    public function parseDynamicContent(string $content, SupplierConnection $connection)
    {
        $now = now();
        $supplierId = $connection->supplier_id;
        $supplierName = strtoupper($connection->supplier?->name ?? '');

        // Si es Mafarta o Cobeca y no tiene mapeado el active_ingredient en la estructura de BD, auto-asignar estructura estándar
        if (str_contains($supplierName, 'MAFARTA') || str_contains($supplierName, 'COBECA') || (int)$supplierId === 23 || (int)$supplierId === 1011) {
            $hasActiveIngredient = collect($connection->structure)->contains(fn($m, $k) => ($m['target'] ?? $k) === 'active_ingredient');
            if (!$hasActiveIngredient) {
                $standardMafartaStructure = [
                    "12" => [ "type" => "string", "target" => "cod_supplier", "file_field" => "cod_articulo" ],
                    "13" => [ "type" => "string", "target" => "barcode_match", "file_field" => "cod_barra" ],
                    "14" => [ "type" => "string", "target" => "name", "file_field" => "desc_articulo" ],
                    "17" => [ "type" => "integer", "target" => "quantity", "file_field" => "existencia" ],
                    "20" => [ "type" => "decimal", "target" => "unit_cost", "file_field" => "monto_final" ],
                    "28" => [ "type" => "date", "target" => "expiration", "file_field" => "fecha_Expire_ned" ],
                    "29" => [ "type" => "string", "target" => "active_ingredient", "file_field" => "desc_componente_base" ],
                    "30" => [ "type" => "string", "target" => "laboratory", "file_field" => "desc_proveedor" ]
                ];
                $connection->update(['structure' => $standardMafartaStructure]);
                $connection->structure = $standardMafartaStructure;
            }
        }

        // Auto-asignación de estructura para Droguería Continental si viene vacía en BD
        $isContinental = str_contains($supplierName, 'CONTIN')
            || str_contains(strtolower($connection->host ?? ''), '186.167.68.54')
            || in_array((int)$supplierId, [1032]);

        if ($isContinental) {
            $hasName = collect($connection->structure)->contains(fn($m, $k) => ($m['target'] ?? $k) === 'name');
            if (!$hasName) {
                $standardContinentalStructure = [
                    [ "target" => "cod_supplier", "file_field" => "A", "type" => "string" ],
                    [ "target" => "barcode_match", "file_field" => "B", "type" => "string" ],
                    [ "target" => "name", "file_field" => "C", "type" => "string" ],
                    [ "target" => "expiration", "file_field" => "D", "type" => "date", "format" => "d/m/Y" ],
                    [ "target" => "unit_cost_usd", "file_field" => "G", "type" => "decimal" ],
                    [ "target" => "quantity", "file_field" => "H", "type" => "integer" ],
                    [ "target" => "laboratory", "file_field" => "I", "type" => "string" ]
                ];
                try {
                    $connection->update(['structure' => $standardContinentalStructure, 'has_header' => false]);
                } catch (\Throwable) {}
                $connection->structure = $standardContinentalStructure;
                $connection->has_header = false;
            }
        }

        // Auto-asignación de estructura para Cristmedicals si viene vacía en BD
        $isCristmedicals = str_contains($supplierName, 'CRIST')
            || str_contains(strtolower($connection->host ?? ''), 'cristmedicals')
            || in_array((int)$supplierId, [3, 21, 1002]);

        if ($isCristmedicals) {
            $hasName = collect($connection->structure)->contains(fn($m, $k) => ($m['target'] ?? $k) === 'name');
            if (!$hasName) {
                $standardCristStructure = [
                    [ "target" => "name", "file_field" => "des_art", "type" => "string" ],
                    [ "target" => "barcode_match", "file_field" => "codigo_barra", "type" => "string" ],
                    [ "target" => "unit_cost_usd", "file_field" => "precio_con_descuento", "type" => "decimal" ],
                    [ "target" => "cod_supplier", "file_field" => "co_art", "type" => "string" ]
                ];
                try {
                    $connection->update(['structure' => $standardCristStructure]);
                } catch (\Throwable) {}
                $connection->structure = $standardCristStructure;
            }
        }

        $structure = $connection->structure;
        $has_header = $connection->has_header;

        // Normalizar la estructura para soportar tanto el formato antiguo (estructurado) 
        // como el nuevo (plano de importaciones manuales)
        $normalizedStructure = collect($structure)->map(function ($meta, $key) {
            if (is_array($meta) && isset($meta['target'])) {
                return $meta;
            }
            // Formato plano: $key es el target, $meta es el campo (nombre o letra de columna)
            return [
                'target' => $key,
                'file_field' => $meta,
                'type' => in_array($key, ['unit_cost', 'unit_cost_usd']) ? 'decimal' : (in_array($key, ['quantity']) ? 'integer' : 'string')
            ];
        })->filter(function($f, $k) {
            $target = $f["target"] ?? null;
            return $target && !is_numeric($target);
        });

        $lines = array_filter(explode("\n", trim($content)), "trim");

        $barcodes = [];

        // ignora la primera fila si contiene encabezados en vez de registros
        $headerMap = [];
        $headerLine = '';
        if ($has_header) {
            $headerLine = array_shift($lines);
        }

        $usdCurrency = ExchangeRate::orderByDesc('created_at')
            ->where('currency_code', '=', 'BS')
            ->first();

        if (!isset($usdCurrency)) {
            $exitCode = Artisan::call("app:update-exchange-rate");

            if ($exitCode === 0) {
                $exchange_rate = ExchangeRate::orderByDesc('created_at')
                    ->where('currency_code', '=', 'BS')
                    ->first();

            } else {
                \Log::error("Failed to fetch exchange rate");
                throw new \Exception("No se pudo guardar la tasa del día BS");
            }
        }

        $structure_for_parsing = json_decode($connection->parse_using ?? '');

        // Calcular offsets de columna desde la cabecera si el archivo es de ancho fijo/espaciado
        $headerOffsets = [];
        if ($has_header && !empty($headerLine) && !str_contains($headerLine, ';') && !str_contains($headerLine, "\t")) {
            preg_match_all('/\S+/', $headerLine, $matches, PREG_OFFSET_CAPTURE);
            if (!empty($matches[0]) && count($matches[0]) > 1) {
                $headerOffsets = array_map(fn($m) => $m[1], $matches[0]);
            }
        }

        $splitLine = function (string $l) use ($headerOffsets) {
            if (str_contains($l, ';')) {
                return array_map(function ($v) {
                    return trim(trim($v), '"\'');
                }, explode(';', $l));
            }
            if (str_contains($l, "\t")) {
                return explode("\t", $l);
            }
            if (!empty($headerOffsets)) {
                $cols = [];
                $count = count($headerOffsets);
                for ($i = 0; $i < $count; $i++) {
                    $start = $headerOffsets[$i];
                    $length = isset($headerOffsets[$i + 1]) ? ($headerOffsets[$i + 1] - $start) : null;
                    if ($start < strlen($l)) {
                        $cols[] = trim($length !== null ? substr($l, $start, $length) : substr($l, $start));
                    } else {
                        $cols[] = '';
                    }
                }
                return $cols;
            }
            return preg_split('/\s{2,}/', trim($l)) ?: [$l];
        };

        if ($has_header && !empty($headerLine)) {
            if (!empty($structure_for_parsing)) {
                $headerLine = $this->parseFixedWidth($headerLine, $structure_for_parsing);
            }
            // Remove BOM if present
            $headerLine = preg_replace('/^\xEF\xBB\xBF/', '', $headerLine);
            $headers = $splitLine($headerLine);
            $headerMap = array_flip(array_map('trim', $headers));
        }

        // Helper para obtener el índice de la columna basado en el mapeo y los encabezados
        $getIdx = function ($meta, $originalKey) use ($headerMap) {
            $fileField = isset($meta['file_field']) && is_string($meta['file_field']) ? trim($meta['file_field']) : null;
            $excelColIdx = $fileField !== null ? $this->colIndex($fileField) : null;

            // Si la clave original es numérica y coincide exactamente con la letra de columna (A=0, B=1, etc.), usar índice directo
            if ($excelColIdx !== null && is_numeric($originalKey) && (int) $originalKey === $excelColIdx) {
                return $excelColIdx;
            }

            // Prioridad 1: Coincidencia por nombre de encabezado si está disponible
            if (!empty($headerMap) && $fileField !== null && isset($headerMap[$fileField])) {
                return $headerMap[$fileField];
            }
            // Prioridad 2: Si file_field es una letra (estilo Excel), convertir a índice
            if ($excelColIdx !== null) {
                return $excelColIdx;
            }
            // Prioridad 3: Usar la clave original como índice numérico si es posible
            return is_numeric($originalKey) ? (int) $originalKey : null;
        };

        $barcodeMeta = $normalizedStructure->first(fn($f) => ($f["target"] ?? null) === "barcode_match");
        $barcodeOriginalKey = $normalizedStructure->search(fn($f) => ($f["target"] ?? null) === "barcode_match");

        $barcodeIdx = null;
        if ($barcodeMeta) {
            $barcodeIdx = $getIdx($barcodeMeta, $barcodeOriginalKey);
        }

        foreach ($lines as $line) {
            if (!empty($structure_for_parsing)) {
                $line = $this->parseFixedWidth($line, $structure_for_parsing);
            }
            $cols = $splitLine($line);

            if ($barcodeIdx !== null && isset($cols[$barcodeIdx])) {
                $barcodes[] = trim($cols[$barcodeIdx] ?? "");
            }
        }

        $barcodes = array_unique(array_filter($barcodes));
        $products = Product::with(['laboratory' => fn($q) => $q->select(['id', 'name'])])
            ->whereIn("barcode", $barcodes)
            ->select(['id', 'barcode', 'laboratory_id', 'active_ingredient'])
            ->get()
            ->keyBy("barcode");

        $supplierModel = $connection->supplier;
        $comparatorMode = $supplierModel->comparator_discount_mode ?? 'original';
        $comparatorPct = (float) ($supplierModel->comparator_discount_percentage ?? 0);

        $result = collect($lines)->map(function (string $line, $key) use ($normalizedStructure, $now, $usdCurrency, $supplierId, $products, $structure_for_parsing, $headerMap, $getIdx, $splitLine, $comparatorMode, $comparatorPct) {
            if (!empty($structure_for_parsing)) {
                $line = $this->parseFixedWidth($line, $structure_for_parsing);
            }
            $cols = $splitLine($line);
            
            $entry = [
                "supplier_id" => $supplierId,
                "created_at" => $now,
                "updated_at" => $now,
                "connection_date" => $now,
                "laboratory" => null,
                "product_id" => null,
                "unit_cost_with_discount" => null,
                "unit_cost_usd_with_discount" => null,
            ];

            $hasUnitCostUsd = $normalizedStructure->contains('target', 'unit_cost_usd');

            $missingBarcode = false;

            $quantity = 0;
            foreach ($normalizedStructure as $originalKey => $meta) {
                $idx = $getIdx($meta, $originalKey);
                if ($idx === null || !isset($cols[$idx]))
                    continue;

                $raw = $cols[$idx];
                $value = trim($raw);

                switch ($meta["type"]) {
                    case "string":
                        $entry[$meta["target"]] = $value;
                        break;

                    case "integer":
                        $entry[$meta["target"]] = $value;
                        break;

                    case "decimal":
                        $trimmedVal = trim($value);
                        $trimmedVal = preg_replace('/[^\d.,-]/', '', $trimmedVal);
                        if (empty($trimmedVal)) {
                            $cleanValue = "0.00";
                        } elseif (str_contains($trimmedVal, '.') && str_contains($trimmedVal, ',')) {
                            $cleanValue = str_replace(',', '.', str_replace('.', '', $trimmedVal));
                        } elseif (str_contains($trimmedVal, ',')) {
                            $cleanValue = str_replace(',', '.', $trimmedVal);
                        } else {
                            if (preg_match('/^\d{1,3}\.\d{3}$/', $trimmedVal)) {
                                $cleanValue = str_replace('.', '', $trimmedVal);
                            } else {
                                $cleanValue = $trimmedVal;
                            }
                        }
                        if (is_numeric($cleanValue)) {
                            $newValue = number_format((float) $cleanValue, 2, ".", "");

                            if (in_array($meta["target"], ["exisMerida", "exisCaracas", "exisOriente", "quantity"])) {
                                $quantity += (float) $cleanValue;
                                break;
                            }

                            // Si ya tiene la columna especifica unit_cost_usd en el archivo
                            if ($hasUnitCostUsd) {
                                $entry[$meta["target"]] = $newValue;
                                if ($meta["target"] === "unit_cost_usd" && empty($entry["unit_cost"])) {
                                    $entry["unit_cost"] = number_format(
                                        (float) ($newValue * ($usdCurrency->rate ?? 1)),
                                        2,
                                        ".",
                                        ""
                                    );
                                }
                                break;
                            } else {
                                if (isset($meta["currency"]) && $meta["currency"] === "usd") {
                                    $entry[$meta["target"]] = number_format(
                                        (float) ($newValue * ($usdCurrency->rate ?? 1)),
                                        2,
                                        ".",
                                        ""
                                    );
                                    if ($meta["target"] === "unit_cost") {
                                        $entry["unit_cost_usd"] = $newValue;
                                    }
                                    break;
                                } else {
                                    $entry[$meta["target"]] = $newValue;
                                    // Solo calcular unit_cost_usd si la columna actual es el costo unitario (unit_cost)
                                    if ($meta["target"] === "unit_cost") {
                                        $entry["unit_cost_usd"] = number_format(
                                            (float) ($newValue / ($usdCurrency->rate ?? 1)),
                                            2,
                                            ".",
                                            ""
                                        );
                                    }
                                    break;
                                }
                            }
                        } else {
                            $entry[$meta["target"]] = null;
                        }
                        break;

                    case "date":
                        if ($value === "0000-00-00" || $value === "-0001-11-30" || strtoupper($value) === "NULL" || trim($value) === "") {
                            $entry[$meta["target"]] = null;
                            break;
                        }

                        $parsedDate = $this->parseDate($value);
                        if ($parsedDate) {
                            $entry[$meta["target"]] = $parsedDate;
                            break;
                        }

                        $dt = \DateTime::createFromFormat("Y-m-d", "{$value}-01");
                        if ($dt && $dt->format("Y-m") === $value) {
                            $entry[$meta["target"]] = $dt->format("Y-m-d");
                            break;
                        }

                        $entry[$meta["target"]] = null;
                        break;
                }

                if ($meta["target"] === "barcode_match" && $value !== "") {
                    $product = $products->get($value);

                    if ($product) {
                        $entry["laboratory"] = $product?->laboratory?->name ?? $entry["laboratory"] ?? null;
                        $entry["product_id"] = $product?->id;
                        if (empty($entry["active_ingredient"]) && !empty($product->active_ingredient)) {
                            $entry["active_ingredient"] = $product->active_ingredient;
                        }
                    } else {
                        $missingBarcode = true; // lo marcamos para crear luego
                    }
                }
            }
            
            // Aplicar descuento si existe (mapeado en DB o Config)
            $discount = isset($entry['discount_percentage']) ? (float)$entry['discount_percentage'] : 0;
            if ($discount > 0) {
                $isLacrifort = (isset($entry['name']) && str_contains(strtoupper($entry['name']), 'LACRIFORT'));
                $oldBs = $entry['unit_cost'] ?? 0;

                if (isset($entry['unit_cost']) && is_numeric($entry['unit_cost'])) {
                    $entry['unit_cost'] = (float)$entry['unit_cost'] * (1 - ($discount / 100));
                }
                
                // Recalcular USD basado en el nuevo BS para mantener consistencia absoluta
                $entry['unit_cost_usd'] = number_format(
                    (float) ($entry['unit_cost'] / ($usdCurrency->rate ?? 1)),
                    2, ".", ""
                );

                if ($isLacrifort) {
                    try {
                        $logDir = storage_path('logs');
                        if (!is_dir($logDir)) {
                            @mkdir($logDir, 0755, true);
                        }
                        $logFile = $logDir . DIRECTORY_SEPARATOR . 'supplier_debug_' . date('Y-m-d') . '.log';
                        $logMsg = "[" . date('Y-m-d H:i:s') . "] 🎯 LACRIFORT DETECTED: Original BS: {$oldBs}, Discount: {$discount}%, Final BS: {$entry['unit_cost']}, Final USD: {$entry['unit_cost_usd']}, Rate: {$usdCurrency->rate}\n";
                        @file_put_contents($logFile, $logMsg, FILE_APPEND);
                    } catch (\Throwable) {
                    }
                }
            }

            $cost1 = isset($entry["unit_cost_usd"]) && is_numeric($entry["unit_cost_usd"]) ? (float)$entry["unit_cost_usd"] : null;
            $cost2 = isset($entry["unit_cost_usd_with_discount"]) && is_numeric($entry["unit_cost_usd_with_discount"]) ? (float)$entry["unit_cost_usd_with_discount"] : null;

            // Si Costo 2 no viene o es 0, toma Costo 1; si Costo 1 está vacío, toma Costo 2
            if (($cost2 === null || $cost2 <= 0) && ($cost1 !== null && $cost1 > 0)) {
                $cost2 = $cost1;
            } elseif (($cost1 === null || $cost1 <= 0) && ($cost2 !== null && $cost2 > 0)) {
                $cost1 = $cost2;
            }

            if ($comparatorMode === 'apply_discount' && $comparatorPct > 0 && $cost1 !== null && $cost1 > 0) {
                $cost2 = round($cost1 * max(0, 1 - ($comparatorPct / 100)), 2);
            } elseif ($comparatorMode === 'none' && $cost1 !== null && $cost1 > 0) {
                $cost2 = $cost1;
            }

            $entry["unit_cost"] = $cost1;
            $entry["unit_cost_usd"] = $cost1;
            $entry["unit_cost_with_discount"] = $cost2;
            $entry["unit_cost_usd_with_discount"] = $cost2;

            if (!isset($entry["quantity"]))
                $entry["quantity"] = $quantity;

            return $entry;
        });


        return $result->toArray();
    }

    public function invoiceTxtParser(string $content, SupplierConnection $connection, array &$seenInvoiceNumbers = [], ?string $overrideInvoiceNumber = null): array
    {
        $structure = $connection->invoice_structure;
        if (empty($structure) || empty($structure['lines']) || !is_array($structure['lines'])) {
            return [];
        }

        $lines = array_filter(explode("\n", trim($content)), "trim");
        $separator = $structure["separator"] ?? ";";

        $invoices = [];
        $bufferLines = [];

        $barcodeField = false;
        foreach ($structure["lines"] as $idx => $meta) {
            $fName = is_array($meta) ? ($meta['field'] ?? $meta['target'] ?? $meta['name'] ?? null) : null;
            if ($fName === 'barcode' || $fName === 'barcode_match') {
                $barcodeField = $idx;
                break;
            }
        }
        $barcodes = [];
        $mode = $structure['mode'] ?? 'grouped';

        foreach ($lines as $line) {
            $cols = explode($separator, $line);
            if ($separator == "\t") {
                $cols = explode(';', $this->convertLineToCSV($line));
            }

            $tipo = trim($cols[0] ?? "");

            if (($tipo === "R" || $tipo === '01') && $barcodeField !== false) {
                $barcode = trim($cols[$barcodeField] ?? "");
                if ($barcode !== "") {
                    $barcodes[] = $barcode;
                }
            }

            if ($mode === 'flat' && $barcodeField !== false) {
                $barcode = trim($cols[$barcodeField] ?? "");
                if ($barcode !== "") {
                    $barcodes[] = $barcode;
                }
            }
        }

        $products = Product::withoutGlobalScopes()->withTrashed()->whereIn("barcode", array_unique($barcodes))->get()->keyBy("barcode");

        if ($mode === 'flat') {
            $invoiceGroups = [];

            foreach ($lines as $line) {
                $cols = explode($separator, $line);

                // Encabezado desde la misma línea
                $header = [];
                foreach ($structure['header'] as $index => $meta) {
                    $raw = $cols[$index] ?? '';
                    $fieldName = is_array($meta) ? ($meta['field'] ?? $meta['target'] ?? $meta['name'] ?? null) : null;
                    if ($fieldName) {
                        $header[$fieldName] = $this->castValue($raw, $meta);
                    }
                }

                if (in_array($connection->supplier_id, [23])) {
                    if (isset($header["tax_amount"])) {
                        $header["taxable_base"] = (floatval($header["tax_amount"]) * 100) / 16; // Suponiendo 16% de IVA
                        $header["exempt_amount"] = floatval($header["total_amount"]) - floatval($header["tax_amount"]) - floatval($header["taxable_base"]);
                    } else {
                        $header['exempt_amount'] = $header["total_amount"];
                    }
                }

                $exchangeRate = floatval($header['exchange_rate'] ?? 0);
                if ($exchangeRate <= 0) {
                    $exchangeRate = floatval(\App\Models\ExchangeRate::whereIn('currency_code', ['BS', 'VES'])->orderByDesc('created_at')->value('rate') ?? 0);
                    if ($exchangeRate > 0) {
                        $header['exchange_rate'] = $exchangeRate;
                    }
                }
                $totalAmount = floatval($header['total_amount'] ?? 0);
                if ($exchangeRate > 0) {
                    $header['total_usd'] = number_format($totalAmount / $exchangeRate, 2, '.', '');
                } else {
                    $header['total_usd'] = 0.00;
                }

                $invoiceNumber = $overrideInvoiceNumber ?? ($header['invoice_number'] ?? null);
                $header['invoice_number'] = $invoiceNumber;

                if (!$invoiceNumber || in_array($invoiceNumber, $seenInvoiceNumbers))
                    continue;

                // Línea de producto
                $lineData = [];
                $ivaTaxValue = 0;
                $lineData['tax_enabled'] = 0;

                foreach ($structure['lines'] as $index => $meta) {
                    $raw = $cols[$index] ?? '';
                    $fieldName = is_array($meta) ? ($meta['field'] ?? $meta['target'] ?? $meta['name'] ?? null) : null;
                    if ($fieldName) {
                        $value = $this->castValue($raw, $meta);
                        $lineData[$fieldName] = $value;

                        if ($fieldName === "porcentaje_iva" && is_numeric($value)) {
                            $ivaTaxValue = floatval($value);
                        }
                    }
                }

                if ($ivaTaxValue > 0) {
                    $lineData['tax_enabled'] = 1;
                }

                $unitCost = floatval($lineData["unit_cost"] ?? 0);
                $quantity = intval($lineData["quantity"] ?? 0);
                $lineData["total_cost"] = number_format($unitCost * $quantity, 2, '.', '');

                $rawBarcode = $lineData['barcode'] ?? null;
                $barcode = $rawBarcode !== null ? trim((string) $rawBarcode) : null;

                // Buscar o crear producto (incluyendo variantes y productos pendientes)
                if ($barcode !== null && $barcode !== '') {
                    $lineData['barcode'] = $barcode;
                    $product = $products->get($barcode);
                    if (!$product) {
                        $product = $this->createProductFromInvoice($lineData, $connection->supplier_id);
                        if ($product) {
                            $products->put($barcode, $product);
                        }
                    }
                    $lineData['product_id'] = $product?->id;
                }

                $isVitalClinic = str_contains(strtolower($connection->host ?? ''), 'vitalclinic')
                    || str_contains(strtolower($connection->supplier?->name ?? ''), 'vitalclinic')
                    || in_array($connection->supplier_id, [15, 1009]);

                if ($isVitalClinic) {
                    if (isset($header["tax_amount"])) {
                        $header["taxable_base"] = (floatval($header["tax_amount"]) * 100) / 16;
                    }
                }

                // Agrupar por número de factura
                if (!isset($invoiceGroups[$invoiceNumber])) {
                    $invoiceGroups[$invoiceNumber] = [
                        'header' => $header,
                        'lines' => [],
                    ];
                }

                $invoiceGroups[$invoiceNumber]['lines'][] = $lineData;
            }

            $invoicesList = [];
            foreach ($invoiceGroups as $number => $invoice) {
                $invoicesList[] = $invoice;
                $seenInvoiceNumbers[] = $number;
            }
            return $invoicesList;
        } else {
            // ✅ Variable para guardar el exchange_rate del header actual
            $currentExchangeRate = null;

            $isDronena = str_contains(strtolower($connection->host ?? ''), 'dronena')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'dronena')
                || in_array($connection->supplier_id, [27, 1014]);
            $isDromega = str_contains(strtolower($connection->host ?? ''), 'dromega')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'dromega')
                || in_array($connection->supplier_id, [9, 15, 38, 1005]);
            $isContinental = str_contains(strtolower($connection->host ?? ''), '186.167.68.54')
                || str_contains(strtolower($connection->supplier?->name ?? ''), 'contin')
                || (int)$connection->supplier_id === 1032;

            // Modo agrupado (por ejemplo, Dronena / Dromega)
            $invoicesList = [];
            $header = null;
            $bufferLines = [];

            foreach ($lines as $line) {
                $cols = explode($separator, $line);
                if ($isDronena) {
                    $cols = explode(";", $this->convertLineToCSV($line));
                }
                $tipo = trim($cols[0] ?? "");

                if ($tipo === "E" || $tipo === '02') {
                    if (!empty($header)) {
                        $invoicesList[] = [
                            "header" => $header,
                            "lines" => $bufferLines,
                        ];
                        $bufferLines = [];
                    }

                    $currentHeader = [];

                    foreach ($structure["header"] as $index => $meta) {
                        $raw = $cols[$index] ?? "";
                        $value = $this->castValue($raw, $meta);
                        $fieldName = is_array($meta) ? ($meta["field"] ?? $meta["target"] ?? $meta["name"] ?? null) : null;
                        if ($fieldName) {
                            $currentHeader[$fieldName] = $value;
                        }
                    }

                    if ($isDronena) {
                        $exchangeRate = floatval($currentHeader['exchange_rate'] ?? 0);
                        $totalAmount = floatval($currentHeader['total_amount'] ?? 0);

                        if ($exchangeRate > 0) {
                            $currentHeader['total_usd'] = number_format($totalAmount / $exchangeRate, 2, '.', '');
                        }
                    }
                    $invoiceNumber = $overrideInvoiceNumber ?? ($currentHeader['invoice_number'] ?? null);
                    $currentHeader['invoice_number'] = $invoiceNumber;

                    if ($invoiceNumber && in_array($invoiceNumber, $seenInvoiceNumbers)) {
                        continue;
                    }

                    if ($isContinental) {
                        $exchangeRate = floatval($currentHeader["exchange_rate"] ?? 0);
                        if ($exchangeRate <= 0 && !empty($cols[4]) && is_numeric($cols[4])) {
                            $exchangeRate = floatval($cols[4]);
                            $currentHeader["exchange_rate"] = $exchangeRate;
                        }

                        // El número de control viene en col 2 si existe. Columna 12 es el código de cliente (ej. 37061)
                        if (!empty($cols[2]) && trim($cols[2]) !== '') {
                            $currentHeader["control_number"] = trim($cols[2]);
                        } else {
                            $currentHeader["control_number"] = null;
                        }

                        // Columna 8 es total_usd, Columna 10 es impuesto IVA en USD
                        $totalUSD = floatval($currentHeader["total_usd"] ?? 0);
                        if ($totalUSD <= 0 && !empty($cols[8]) && is_numeric($cols[8])) {
                            $totalUSD = floatval($cols[8]);
                            $currentHeader["total_usd"] = $totalUSD;
                        }

                        $taxUSD = floatval($currentHeader["tax_amount_usd"] ?? ($cols[10] ?? 0));

                        if ($exchangeRate > 0) {
                            $totalAmt = round($totalUSD * $exchangeRate, 2);
                            $taxAmt = round($taxUSD * $exchangeRate, 2);
                            $currentHeader["total_amount"] = $totalAmt;
                            $currentHeader["tax_amount"] = $taxAmt;

                            if ($taxUSD > 0) {
                                $taxableBaseUsd = round($taxUSD / 0.16, 2);
                                $taxableBase = round($taxableBaseUsd * $exchangeRate, 2);
                                $exempt = round($totalAmt - $taxAmt - $taxableBase, 2);
                                if ($exempt < 0) {
                                    $exempt = 0.00;
                                    $taxableBase = round($totalAmt - $taxAmt, 2);
                                }
                                $currentHeader["taxable_base"] = $taxableBase;
                                $currentHeader["exempt_amount"] = $exempt;
                            } else {
                                $currentHeader["tax_amount"] = 0.00;
                                $currentHeader["taxable_base"] = 0.00;
                                $currentHeader["exempt_amount"] = $totalAmt;
                            }
                        }
                    }

                    if ($isDromega) {
                        $totalUSD = floatval($currentHeader["total_usd"] ?? 0);
                        $exchangeRate = floatval($currentHeader["exchange_rate"] ?? 0);
                        if ($exchangeRate <= 0) {
                            $invDate = !empty($currentHeader["created_invoice_date"]) 
                                ? \Carbon\Carbon::parse($currentHeader["created_invoice_date"])->endOfDay()
                                : now();
                            
                            // Buscar la tasa BCV más cercana a la fecha de emisión de la factura
                            $exchangeRate = floatval(\App\Models\ExchangeRate::whereIn('currency_code', ['BS', 'VES'])
                                ->where('created_at', '<=', $invDate)
                                ->orderByDesc('created_at')
                                ->value('rate') ?? 0);

                            if ($exchangeRate <= 0) {
                                $exchangeRate = floatval(\App\Models\ExchangeRate::whereIn('currency_code', ['BS', 'VES'])->orderByDesc('created_at')->value('rate') ?? 0);
                            }

                            if ($exchangeRate > 0) {
                                $currentHeader['exchange_rate'] = $exchangeRate;
                            }
                        }
                        $currentExchangeRate = $exchangeRate; // ✅ Guardar para las líneas

                        if ($connection->supplier_id !== 9 && $connection->supplier_id !== 1005) {
                            $currentHeader["total_amount"] = $totalUSD * $exchangeRate;
                        }

                        $taxAmount = floatval($currentHeader["tax_amount"] ?? 0);
                        $totalAmt = floatval($currentHeader["total_amount"] ?? 0);

                        if ($taxAmount > 0) {
                            $calculatedBase = round(($taxAmount * 100) / 16, 2);
                            $exempt = round($totalAmt - $taxAmount - $calculatedBase, 2);

                            if ($exempt <= 0.05) {
                                $currentHeader["exempt_amount"] = 0.00;
                                $currentHeader["taxable_base"] = round($totalAmt - $taxAmount, 2);
                            } else {
                                $currentHeader["exempt_amount"] = $exempt;
                                $currentHeader["taxable_base"] = $calculatedBase;
                            }
                        } else {
                            $currentHeader["tax_amount"] = 0.00;
                            $currentHeader["taxable_base"] = 0.00;
                            $currentHeader["exempt_amount"] = $totalAmt;
                        }

                        $currentHeader["status_payment"] = 0;
                    }

                    $header = $currentHeader;
                    if ($invoiceNumber) {
                        $seenInvoiceNumbers[] = $invoiceNumber;
                    }
                }

                if ($tipo === "R" || $tipo === '01') {
                    $lineData = [];
                    $hasIvaTax = false;

                    foreach ($structure["lines"] as $index => $meta) {
                        $raw = $cols[$index] ?? "";
                        $value = $this->castValue($raw, $meta);
                        $fieldName = is_array($meta) ? ($meta["field"] ?? $meta["target"] ?? $meta["name"] ?? null) : null;
                        if ($fieldName) {
                            $lineData[$fieldName] = $value;

                            if ($fieldName === "porcentaje_iva" && is_numeric($value) && $value == 16) {
                                $hasIvaTax = true;
                            }
                        }
                    }

                    if ($isDronena && empty($lineData['lot_number']) && !empty($cols[9])) {
                        $lineData['lot_number'] = trim((string)$cols[9]);
                    }

                    $rawBarcode = $lineData["barcode"] ?? null;
                    $barcode = $rawBarcode !== null ? trim((string) $rawBarcode) : null;

                    // Buscar o crear producto si no existe (incluyendo variantes y pendientes)
                    if ($barcode !== null && $barcode !== '') {
                        $lineData["barcode"] = $barcode;
                        $product = $products->get($barcode);
                        if (!$product) {
                            $product = $this->createProductFromInvoice($lineData, $connection->supplier_id);
                            if ($product) {
                                $products->put($barcode, $product);
                            }
                        }
                        $lineData['product_id'] = $product?->id;
                    }

                    $unitCost = floatval($lineData["unit_cost"] ?? 0);
                    $quantity = intval($lineData["quantity"] ?? 0);
                    $lineData["total_cost"] = $unitCost * $quantity;

                    if ($hasIvaTax) {
                        $lineData["tax_enabled"] = 1;
                    }

                    $bufferLines[] = $lineData;
                }
            }

            if (!empty($header)) {
                $invoicesList[] = [
                    "header" => $header,
                    "lines" => $bufferLines,
                ];
            }
            return $invoicesList;
        }
    }

    private function createProductFromInvoice(array $lineData, int $supplierId): ?Product
    {
        $barcode = isset($lineData['barcode']) ? trim((string) $lineData['barcode']) : '';

        if ($barcode === '') {
            return null;
        }

        // Verificar si ya existe en products (incluyendo pendientes, eliminados lógicos y físicos)
        $existingProduct = Product::withoutGlobalScopes()->withTrashed()->where('barcode', $barcode)->first();
        if ($existingProduct) {
            if ($existingProduct->trashed()) {
                $existingProduct->restore();
            }
            return $existingProduct;
        }

        // Buscar coincidencia en código de barras de variantes para reutilizar el producto padre
        if (\Illuminate\Support\Facades\Schema::hasTable('product_variants')) {
            $variant = \App\Models\ProductVariant::where('barcode', $barcode)->first();
            if ($variant && $variant->product_id) {
                $parentProduct = Product::withoutGlobalScopes()->withTrashed()->find($variant->product_id);
                if ($parentProduct) {
                    if ($parentProduct->trashed()) {
                        $parentProduct->restore();
                    }
                    return $parentProduct;
                }
            }
        }

        // Buscar coincidencia en códigos de barras alternos para evitar duplicados en cuarentena
        if (\Illuminate\Support\Facades\Schema::hasTable('product_barcodes')) {
            $altBarcode = \App\Models\ProductBarcode::where('barcode', $barcode)->first();
            if ($altBarcode && $altBarcode->product_id) {
                $parentProduct = Product::withoutGlobalScopes()->withTrashed()->find($altBarcode->product_id);
                if ($parentProduct) {
                    if ($parentProduct->trashed()) {
                        $parentProduct->restore();
                    }
                    return $parentProduct;
                }
            }
        }

        try {
            $productName = $lineData['descripcion_producto'] ?? $lineData['name'] ?? $lineData['descripcion'] ?? 'Producto desde factura';
            $activeIngredient = 'N/A';

            // Intentar pre-poblar nombre y principio activo desde catálogo maestro si está disponible
            try {
                if (\Illuminate\Support\Facades\Schema::connection('master_catalog')->hasTable('products')) {
                    $masterProduct = \Illuminate\Support\Facades\DB::connection('master_catalog')
                        ->table('products')
                        ->select(['name', 'active_ingredient'])
                        ->where('barcode', $barcode)
                        ->first();
                    if ($masterProduct) {
                        if (!empty($masterProduct->name) && $productName === 'Producto desde factura') {
                            $productName = $masterProduct->name;
                        }
                        if (!empty($masterProduct->active_ingredient)) {
                            $activeIngredient = $masterProduct->active_ingredient;
                        }
                    }
                }
            } catch (\Throwable) {
                // Ignorar si no existe conexión master_catalog (ej. SQLite en tests)
            }

            $newProduct = Product::create([
                'barcode' => $barcode,
                'name' => $productName,
                'active_ingredient' => $activeIngredient,
                'laboratory_id' => null,
                'origin_id' => null,
                'category_id' => null,
                'group_id' => null,
                'unit_cost' => floatval($lineData['unit_cost'] ?? 0),
                'sale_price' => floatval($lineData['unit_cost'] ?? 0),
                'iva' => isset($lineData['tax_enabled']) && $lineData['tax_enabled'] == 1 ? 1 : 0,
                'is_colombian_origin' => false,
                'psychotropic' => false,
                'stock' => 0,
                'sales_average' => 0,
                'is_pending_approval' => true,
            ]);

            return $newProduct;
        } catch (\Exception $e) {
            \Log::error('❌ Error al crear producto desde factura', [
                'supplier_id' => $supplierId,
                'barcode' => $barcode,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function castValue(mixed $raw, array $meta): mixed
    {
        if ($raw === null) return null;
        if (is_array($raw) || is_object($raw)) return null;
        $value = is_string($raw) ? trim(str_replace('"', '', $raw)) : (string) $raw;

        return match ($meta["type"]) {
            "string" => $value,
            "integer" => is_numeric($value) ? (int) $value : null,
            "decimal" => is_numeric($value)
            ? number_format(
                (float) $value / (isset($meta['decimals']) && $meta['decimals'] ? 100 : 1),
                2,
                ".",
                ""
            )
            : null,
            "date" => $this->parseDate($value, preferredFormat: $meta["format"] ?? null),
            "boolean" => is_numeric($value) && floatval($value) > 0 ? true : false,
            default => $value,
        };
    }

    private function parseDate(mixed $value, ?string $preferredFormat = null): ?string
    {
        if ($value === null) return null;
        $value = (string) $value;
        if ($value === "" || $value === "0000-00-00" || strtoupper($value) === "NULL") {
            return null;
        }

        $formats = array_filter([
            $preferredFormat,
            "Y-m-d",
            "d/m/Y",
            "d-m-Y",
            "m/d/Y",
            "Ymd",
            "Y-m-d\TH:i:s",
            "Y-m-d\TH:i:s.u\Z",
            "Y-m-d\TH:i:sP",
        ]);

        foreach ($formats as $format) {
            $date = \DateTime::createFromFormat($format, $value);
            if ($date && $date->format($format) === $value) {
                return $date->format("Y-m-d");
            }
        }

        return null;
    }

    public function fetchFromAPI($token, $data, $client, $path, $method = 'post'): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json'
        ];

        if ($token) {
            $headers['Authorization'] = str_starts_with(strtolower($token), 'bearer ') ? $token : "Bearer $token";
            $headers['autorizacion'] = $token;
        }

        $method = strtolower($method);
        $lastError = null;

        try {
            $http = Http::withHeaders($headers)
                ->withoutVerifying()
                ->timeout(30);

            if ($method === 'post') {
                $response = $http->post($path, is_array($data) ? $data : []);
            } else {
                $response = $http->get($path, is_array($data) && !empty($data) ? $data : []);
            }

            if ($response->successful()) {
                $json = $response->json();
                if (is_array($json)) {
                    return $json;
                }
                $decoded = json_decode($response->body(), true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            } else {
                $bodyPreview = substr($response->body(), 0, 500);
                $lastError = "HTTP {$response->status()}: {$bodyPreview}";
                Log::warning("API Request returned status {$response->status()} for {$path}", [
                    'body_preview' => $bodyPreview
                ]);
            }
        } catch (\Throwable $e) {
            $lastError = $e->getMessage();
            Log::error("Http:: client error for {$path}: " . $e->getMessage());
        }

        $productResponse = [];
        try {
            $client->{$method}(
                $path,
                $headers,
                $method === 'post' ? json_encode($data) : null
            )->then(function (ResponseInterface $response) use (&$productResponse, $path) {
                $body = (string) $response->getBody();
                $productResponse = json_decode($body, true);
            }, function (\Exception $e) use (&$lastError, $path) {
                if (!$lastError) {
                    $lastError = $e->getMessage();
                }
                Log::error('ReactPHP API Error: ' . $e->getMessage(), ['url' => $path]);
            });

            Loop::run();
        } catch (\Throwable $e) {
            if (!$lastError) {
                $lastError = $e->getMessage();
            }
        }

        if (empty($productResponse) && !empty($lastError)) {
            Log::error("❌ [API ERROR] Fallo al consultar {$path}: {$lastError}");
            throw new Exception("Error al consultar API ({$path}): {$lastError}");
        }

        return $productResponse ?? [];
    }

    private function parseNestedInvoice(array $invoice, SupplierConnection $connection): array
    {
        $structure = $connection->invoice_structure;
        $header = [];
        foreach ($structure['header'] as $index => $meta) {
            $fieldName = is_array($meta) ? ($meta['field'] ?? $meta['target'] ?? $meta['name'] ?? null) : null;
            $origField = is_array($meta) ? ($meta['original_field'] ?? $meta['field'] ?? null) : null;
            if ($fieldName) {
                $header[$fieldName] = $this->castValue($invoice[$origField] ?? null, $meta);
            }
        }

        $lines = [];
        foreach ($invoice['articulos'] as $article) {
            $lineData = [];
            foreach ($structure['lines'] as $index => $meta) {
                $fieldName = is_array($meta) ? ($meta['field'] ?? $meta['target'] ?? $meta['name'] ?? null) : null;
                $origField = is_array($meta) ? ($meta['original_field'] ?? $meta['field'] ?? null) : null;
                if ($fieldName) {
                    $lineData[$fieldName] = $this->castValue($article[$origField] ?? null, $meta);
                }
            }
            // Cálculos básicos de línea
            $unitCost = floatval($lineData["unit_cost"] ?? 0);
            $quantity = intval($lineData["quantity"] ?? 0);
            $lineData["total_cost"] = number_format($unitCost * $quantity, 2, '.', '');
            $lines[] = $lineData;
        }

        return [
            'header' => $header,
            'lines' => $lines
        ];
    }

    public function buildPayload(SupplierConnection $connection, string $endpoint, $extra = null): ?array
    {
        $supplierId = $connection->supplier_id;
        $supplier = $connection->supplier ?? \App\Models\Supplier::find($supplierId);
        $supplierName = strtolower($supplier?->name ?? '');
        $host = strtolower($connection->host ?? '');

        $candidates = [
            app_path("SupplierConfigs/{$supplierId}.php"),
        ];

        if (!empty($supplierName)) {
            $candidates[] = app_path("SupplierConfigs/" . \Illuminate\Support\Str::slug($supplierName, '') . ".php");
            $candidates[] = app_path("SupplierConfigs/" . \Illuminate\Support\Str::slug($supplierName, '_') . ".php");
            $candidates[] = app_path("SupplierConfigs/" . \Illuminate\Support\Str::slug($supplierName, '-') . ".php");
        }

        // Aliases por contenido de nombre o host
        if (str_contains($host, 'cristmedicals') || str_contains($supplierName, 'crist')) {
            $candidates[] = app_path("SupplierConfigs/1002.php");
        }

        if (str_contains($host, 'cobeca') || str_contains($supplierName, 'mafarta') || str_contains($supplierName, 'cobeca')) {
            $candidates[] = app_path("SupplierConfigs/1011.php");
        }

        $configPath = null;
        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) {
                $configPath = $candidate;
                break;
            }
        }

        if (!$configPath) {
            return null;
        }

        $config = require $configPath;

        if (!isset($config[$endpoint])) {
            return null;
        }

        $payload = $config[$endpoint];

        if (is_callable($payload)) {
            return $payload($connection, $extra);
        }

        return $payload;
    }

    public function convertJsonArrayToCsvString(array $data): string
    {
        if (empty($data)) {
            return '';
        }

        // Normalizar filas y sumar stock regional si existe
        $normalizedData = [];
        foreach ($data as $row) {
            $rowArray = (array) $row;
            if (isset($rowArray['stock_por_region']) && is_array($rowArray['stock_por_region'])) {
                $totalStock = 0;
                foreach ($rowArray['stock_por_region'] as $region) {
                    $totalStock += (int) (is_array($region) ? ($region['disponible'] ?? 0) : ($region->disponible ?? 0));
                }
                $rowArray['existencia'] = $totalStock;
                $rowArray['stock'] = $totalStock;
                $rowArray['quantity'] = $totalStock;
            }
            $normalizedData[] = $rowArray;
        }

        $csv = fopen('php://temp', 'r+');

        // Escribir encabezados
        $first = (array) ($normalizedData[0] ?? []);
        fputcsv($csv, array_keys($first), ';', '"', '\\');

        // Escribir filas
        foreach ($normalizedData as $rowArray) {
            fputcsv($csv, array_map(function ($value) {
                return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
            }, $rowArray), ';', '"', '\\');
        }

        rewind($csv);
        $csvContent = stream_get_contents($csv);
        fclose($csv);

        return $csvContent;
    }

    public function parseFixedWidth(string $line, array $map, string $encoding = 'UTF-8'): string
    {
        $offset = 0;
        $out = [];

        foreach ($map as $field) {
            $width = (int) $field->width;
            $slice = mb_substr($line, $offset, $width, $encoding);
            $out[] = trim($slice);
            $offset += $width;
        }

        return implode(';', $out);
    }

    public function convertLineToCSV(string $line): string
    {
        $originalLine = $line;

        // Reemplaza caracteres no deseados (espacio duro \xA0 y tabuladores) por un espacio normal
        $line = preg_replace('/[\x{a0}\t]/u', ' ', $line);

        if (preg_match('/^01\s/', $line)) {
            // Verifica si la línea comienza con "01" seguido de un espacio (tipo de registro 01)

            // Divide la línea en dos partes:
            // - $parts[1]: todo desde el inicio hasta antes de los últimos 5 números
            // - $parts[2]: los últimos 5 números (y posiblemente más) al final de la línea
            if (preg_match('/^(01\s+\d+\s+\S+\s+[A-Z]\s+.*?)\s+(\d+\s+\d+\s+\d+\s+\d+\s+\d+.*)$/', $line, $parts)) {
                $prefix = $parts[1];
                $numericTail = $parts[2];

                // Extrae los campos del encabezado del registro 01:
                // - Grupo 1: número de factura
                // - Grupo 2: código del proveedor
                // - Grupo 3: categoría (una letra mayúscula)
                // - Grupo 4: nombre del producto (el resto de la cadena)
                if (preg_match('/^01\s+(\d+)\s+(\S+)\s+([A-Z])\s+(.+)$/', $prefix, $head)) {
                    $invoice = $head[1];
                    $cod_supplier = $head[2];
                    $category = $head[3];
                    $name = trim($head[4]);

                    // Divide la parte numérica final en un máximo de 10 elementos usando espacios como delimitador
                    $nums = preg_split('/\s+/', trim($numericTail), 10);
                    $quantity = $nums[0];
                    $unit_cost = $nums[1];
                    $total_cost = $nums[4];

                    // Busca un código de barras: número de 12 o 13 dígitos rodeado por límites de palabra
                    preg_match('/\b(\d{12,13})\b/', $line, $b);

                    // Busca lote y fecha de vencimiento en formato Dronena: "<lote> <fecha_vencimiento>" (ej. "03127 01/09/2033")
                    $lot = '';
                    $expiration = '';
                    if (preg_match('/\b([A-Za-z0-9\-]{2,20})\s+(\d{2}[\/\-]\d{2}[\/\-]\d{4}|\d{4}[\/\-]\d{2}[\/\-]\d{2}|\d{2}[\/\-]\d{4})\b/', $line, $lotDateMatch)) {
                        $lot = $lotDateMatch[1];
                        $expiration = $lotDateMatch[2];
                    } elseif (preg_match('/\b(\d{2}[\/\-]\d{2}[\/\-]\d{4}|\d{4}[\/\-]\d{2}[\/\-]\d{2}|\d{2}[\/\-]\d{4})\b/', $line, $e)) {
                        $expiration = $e[1] ?? '';
                    }

                    $barcode = $b[1] ?? '';

                    // Elimina cualquier punto y coma del nombre del producto para evitar romper el CSV
                    $name = str_replace(';', '', $name);

                    // Devuelve la línea formateada como CSV con punto y coma como delimitador
                    return implode(';', [
                        '01',
                        $invoice,
                        $cod_supplier,
                        $name,
                        $quantity,
                        $unit_cost,
                        $total_cost,
                        $barcode,
                        $expiration,
                        $lot
                    ]);
                }
            }
        } elseif (preg_match('/^02\s/', $line)) {
            // Verifica si la línea comienza con "02" seguido de un espacio (tipo de registro 02)

            // Normaliza nuevamente espacios duros y tabuladores a espacios simples
            $line = preg_replace('/[\x{a0}\t]/u', ' ', $line);

            // Normaliza abreviaturas de "a.m." y "p.m." (con o sin puntos y espacios) a " AM " y " PM "
            $line = preg_replace('/\s*a\s*\.?\s*m\s*\.?\s*/i', ' AM ', $line);
            $line = preg_replace('/\s*p\s*\.?\s*m\s*\.?\s*/i', ' PM ', $line);

            // Reduce múltiples espacios consecutivos a un solo espacio y elimina espacios al inicio/final
            $line = preg_replace('/\s+/', ' ', trim($line));

            // Extrae la fecha, hora y AM/PM de la línea (espera formato: dd/mm/yyyy hh:mm:ss AM/PM)
            if (!preg_match('/(\d{2}\/\d{2}\/\d{4})\s+(\d{1,2}:\d{2}:\d{2})\s+([AP]M)/i', $line, $dtMatch)) {
                throw new Exception("Datetime not found in 02 line: $originalLine");
            }

            $datePart = $dtMatch[1]; // Fecha en formato dd/mm/yyyy

            // Convierte la fecha a formato Y-m-d (estándar MySQL)
            try {
                $dateTimeObj = \DateTime::createFromFormat('d/m/Y', $datePart);
                if (!$dateTimeObj) {
                    throw new Exception("Invalid date format: $datePart");
                }
                $mysqlDate = $dateTimeObj->format('Y-m-d'); // Ej: "2025-08-04"
            } catch (Exception $e) {
                throw new Exception("Failed to parse date: $datePart");
            }

            // Divide toda la línea en partes usando espacios como separadores
            $parts = preg_split('/\s+/', $line);
            if (count($parts) < 5) {
                throw new Exception("Too few fields in 02 line");
            }

            // El segundo campo es el ID de factura
            $id = $parts[1];

            // Helper function to normalize decimal numbers (comma to dot)
            $normalizeDecimal = function ($val) {
                return str_replace(',', '.', str_replace('.', '', $val)); // Remove thousands sep?, wait.
                // Assuming format like 56.642,40 (EU) or 56642,40
                // User said "56642,40". 
                // Let's safe-guard: replace comma with dot.
                // If there are thousands separators (like dots in EU), we should remove them first?
                // Dronena usually is local (VE/LATAM). 
                // Simplest fix for "56642,40" -> "56642.40" is simple replace.
                // But if input is "56.642,40", simple replace gives "56.642.40" (bad).
                // Let's assume standard "comma as decimal" without thousands sep for now, or handle specifically.
                // The provided example "56642,40" has no thousands separator.
                return str_replace(',', '.', $val);
            };

            $total_amount = $normalizeDecimal($parts[3]);
            // Los dos últimos campos deben ser valores numéricos (montos, cantidades, etc.)
            $exchange_rate = $normalizeDecimal($parts[count($parts) - 2] ?? '');
            $total_usd = $normalizeDecimal($parts[count($parts) - 1] ?? '');

            // AUTO-FIX: Check if total_usd is scaled by 100 (cents vs decimals issue)
            if (is_numeric($total_amount) && is_numeric($exchange_rate) && is_numeric($total_usd) && $exchange_rate > 0) {
                $calculated = $total_amount / $exchange_rate;
                // If the current total_usd is astronomically wrong (e.g. 100x bigger), but correcting by 100 makes it close...
                // Margin of error 2.0 to account for strict rounding diffs
                if (abs($total_usd - $calculated) > 5 && abs(($total_usd / 100) - $calculated) < 5) {
                    $total_usd = $total_usd / 100;
                }
            }

            // Formato de salida para registro 02: tipo;id_factura;total_amount;fecha(Y-m-d);exchange_rate;total_usd
            return implode(';', ['02', $id, $total_amount, $mysqlDate, $exchange_rate, $total_usd]);
        }

        // Si la línea no coincide con ninguno de los formatos esperados, lanza una excepción
        throw new Exception("Failed to parse line: $originalLine");
    }

    private function colIndex(?string $letters): ?int
    {
        if (!$letters || $letters === "N/A" || $letters === "null") {
            return null;
        }
        if (is_numeric($letters)) {
            return (int) $letters;
        }
        $letters = strtoupper(trim($letters));
        $len = strlen($letters);
        if ($len === 0 || $len > 3) return null; // Sanity check for letters (A, AA, AAA)
        
        $index = 0;
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($letters[$i]);
            if ($ord < 65 || $ord > 90) return null;
            $index = $index * 26 + ($ord - 64);
        }
        return $index - 1;
    }

    /**
     * Resuelve en vivo la configuración efectiva de la conexión:
     * - Campos técnicos (host, port, path, invoice_path base, pasv, has_header, estructuras) SIEMPRE mandan desde tovaerp_master (salvo proveedores externos).
     * - Credenciales privadas (username, password, client_code, credit_days_email) permanecen exclusivas del tenant.
     */
    public function resolveEffectiveConnection(SupplierConnection $connection): SupplierConnection
    {
        $normalizeLegacyVitalclinic = static function (SupplierConnection $conn): void {
            $resolvedHost = strtolower(trim((string) ($conn->getAttribute('host') ?? '')));
            if (in_array($resolvedHost, ['ftp1.vitalclinicdrogueria.com', '195.35.33.28'], true)) {
                $conn->setAttribute('host', 'ftp3.vitalclinicdrogueria.com');
            }
            $resolvedPath = trim((string) ($conn->getAttribute('path') ?? ''));
            if (str_contains(strtolower((string) ($conn->getAttribute('host') ?? '')), 'vitalclinic') && ($resolvedPath === '' || $resolvedPath === 'Articulos.txt')) {
                $conn->setAttribute('path', 'Existencia/inventario.txt');
            }
        };

        if (!function_exists('tenancy') || !tenancy()->initialized) {
            $normalizeLegacyVitalclinic($connection);
            return $connection;
        }

        try {
            $supplier = $connection->relationLoaded('supplier')
                ? $connection->supplier
                : $connection->supplier()->first();

            $typeVal = $supplier?->type instanceof \App\Enums\SupplierType
                ? $supplier->type->value
                : (string) ($supplier?->type ?? 'drogueria');

            if ($typeVal === 'externo') {
                return $connection;
            }

            $masterConn = 'master_catalog';
            if (!\Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('supplier_connections')) {
                return $connection;
            }

            $masterSupplierId = $connection->supplier_id;
            if ($supplier && !empty($supplier->rif) && \Illuminate\Support\Facades\Schema::connection($masterConn)->hasTable('suppliers')) {
                $cleanRif = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim((string) $supplier->rif)));
                if ($cleanRif !== '') {
                    $matchedId = \Illuminate\Support\Facades\DB::connection($masterConn)
                        ->table('suppliers')
                        ->whereRaw("UPPER(REPLACE(REPLACE(REPLACE(rif, '-', ''), ' ', ''), '.', '')) = ?", [$cleanRif])
                        ->value('id');
                    if ($matchedId) {
                        $masterSupplierId = (int) $matchedId;
                    }
                }
            }

            $connType = strtolower(trim((string) $connection->type));
            $typeCandidates = match ($connType) {
                'api', 'http' => ['api', 'http'],
                'file', 'email' => ['file', 'email'],
                default => [$connType],
            };

            $masterTemplate = \Illuminate\Support\Facades\DB::connection($masterConn)
                ->table('supplier_connections')
                ->where('supplier_id', $masterSupplierId)
                ->whereIn('type', $typeCandidates)
                ->first();

            if (!$masterTemplate) {
                $normalizeLegacyVitalclinic($connection);
                return $connection;
            }

            // Extraer client_code local antes de aplicar la plantilla del Master
            $clientCode = trim((string) ($connection->getAttribute('client_code') ?? ''));
            if ($clientCode === '') {
                $localInvoicePath = trim((string) str_replace('\\', '/', (string) $connection->getRawOriginal('invoice_path')), '/');
                if ($localInvoicePath !== '') {
                    $parts = explode('/', $localInvoicePath);
                    $lastPart = trim((string) end($parts));
                    if ($lastPart !== '' && ctype_digit($lastPart) && strlen($lastPart) <= 6) {
                        $clientCode = $lastPart;
                    }
                }
            }
            if ($clientCode === '') {
                $localUser = trim((string) ($connection->username ?? ''));
                if ($localUser !== '' && ctype_digit($localUser) && strlen($localUser) <= 6) {
                    $clientCode = $localUser;
                }
            }
            if ($clientCode !== '') {
                $connection->setAttribute('client_code', $clientCode);
            }

            // Sobrescribir campos técnicos desde Master (el Master siempre manda)
            foreach (['host', 'port', 'path', 'parse_using', 'credit_days_cod_col', 'credit_days_col'] as $field) {
                $masterVal = $masterTemplate->$field ?? null;
                if ($masterVal !== null && trim((string) $masterVal) !== '') {
                    $connection->setAttribute($field, $masterVal);
                }
            }

            // Resolver invoice_path combinando la ruta base del Master con el client_code del tenant
            $masterInvoicePath = trim((string) ($masterTemplate->invoice_path ?? ''));
            if ($masterInvoicePath !== '') {
                if (str_contains($masterInvoicePath, '{client_code}')) {
                    if ($clientCode !== '') {
                        $connection->setAttribute('invoice_path', str_replace('{client_code}', $clientCode, $masterInvoicePath));
                    }
                } elseif (preg_match('#^(/?Facturas)/(\d{1,6})$#i', $masterInvoicePath, $m)) {
                    $resolvedPath = $clientCode !== '' ? ($m[1] . '/' . $clientCode) : $masterInvoicePath;
                    $connection->setAttribute('invoice_path', $resolvedPath);
                } elseif (preg_match('#^/?Facturas/?$#i', $masterInvoicePath)) {
                    $resolvedPath = $clientCode !== '' ? (rtrim($masterInvoicePath, '/') . '/' . $clientCode) : $masterInvoicePath;
                    $connection->setAttribute('invoice_path', $resolvedPath);
                } else {
                    $connection->setAttribute('invoice_path', $masterInvoicePath);
                }
            }

            // Preservar session_token local si existe dentro de structure
            $localStruct = $connection->getAttribute('structure');
            $localSessionToken = is_array($localStruct) ? ($localStruct['session_token'] ?? null) : null;

            foreach (['structure', 'secondary_structure', 'tertiary_structure', 'invoice_structure'] as $jsonField) {
                $masterVal = $masterTemplate->$jsonField ?? null;
                if (!empty($masterVal)) {
                    $decoded = is_string($masterVal) ? json_decode($masterVal, true) : $masterVal;
                    if (!empty($decoded)) {
                        if ($jsonField === 'structure' && !empty($localSessionToken) && is_array($decoded)) {
                            $decoded['session_token'] = $localSessionToken;
                        }
                        $connection->setAttribute($jsonField, $decoded);
                    }
                }
            }

            if (isset($masterTemplate->pasv)) {
                $connection->setAttribute('pasv', (bool) $masterTemplate->pasv);
            }
            if (isset($masterTemplate->has_header)) {
                $connection->setAttribute('has_header', (bool) $masterTemplate->has_header);
            }
        } catch (\Throwable $e) {
            Log::debug('No se pudo resolver plantilla técnica desde Master para conexión #' . $connection->id . ': ' . $e->getMessage());
        }

        $normalizeLegacyVitalclinic($connection);

        return $connection;
    }
}

