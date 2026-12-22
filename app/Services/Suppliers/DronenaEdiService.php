<?php

declare(strict_types=1);

namespace App\Services\Suppliers;

use App\Contracts\Suppliers\DronenaEdiServiceInterface;
use App\Helpers\FtpCrypt;
use App\Models\AutoOrder;
use App\Models\Supplier;
use App\Models\SupplierConnection;
use Exception;
use Illuminate\Support\Facades\Log;

class DronenaEdiService implements DronenaEdiServiceInterface
{
    /**
     * Genera el archivo plano de pedido con formato de longitud fija según especificaciones de Droguería Nena.
     *
     * Estructura:
     * D000 <order_id_6_digits>
     * D001 <cod_supplier>
     * D002 <quantity>
     * D003 <name>
     * Separador de línea: \r\n (CR+LF)
     */
    public function generateOrderContent(AutoOrder $autoOrder): string
    {
        $autoOrder->loadMissing(['details.productSupplier', 'details.product']);

        $lines = [];

        // Encabezado: Identificador D000 + Espacio + Número de Pedido
        $orderNumber = (string) $autoOrder->id;
        $lines[] = "D000 {$orderNumber}";

        foreach ($autoOrder->details as $detail) {
            // 1. Priorizar código interno asignado por Droguería Nena (cod_supplier)
            $code = $detail->productSupplier?->cod_supplier;
            if ($code === '0' || $code === 0) {
                $code = null;
            }

            // 2. Si no está en la relación, buscar por product_suppliers_id directo incluyendo archivados
            if (empty($code) && !empty($detail->product_suppliers_id)) {
                $psDirect = \App\Models\ProductSupplier::withTrashed()->find($detail->product_suppliers_id);
                $code = $psDirect?->cod_supplier;
                if ($code === '0' || $code === 0) {
                    $code = null;
                }
            }

            // 3. Buscar en el catálogo de Nena por barcode_match o por relación ignorando '0'
            if (empty($code)) {
                $barcode = $detail->product?->barcode ?? $detail->productSupplier?->barcode_match;
                $nenaPs = \App\Models\ProductSupplier::where('supplier_id', $autoOrder->supplier_id)
                    ->where(function ($q) use ($detail, $barcode) {
                        if (!empty($detail->product_id)) {
                            $q->where('product_id', $detail->product_id);
                        }
                        if (!empty($barcode)) {
                            $q->orWhere('barcode_match', $barcode);
                        }
                    })
                    ->whereNotNull('cod_supplier')
                    ->whereNotIn('cod_supplier', ['0', '', 'NULL'])
                    ->orderByRaw('CASE WHEN product_id = ? THEN 0 ELSE 1 END', [$detail->product_id ?? 0])
                    ->first();

                // Si aún no se encuentra y el supplier_id no coincide con el ID exacto registrado para Nena en la BD
                if (!$nenaPs && !empty($barcode)) {
                    $nenaPs = \App\Models\ProductSupplier::where(function ($q) {
                            $q->whereHas('supplier', function ($sq) {
                                $sq->where('name', 'LIKE', '%NENA%');
                            });
                        })
                        ->where('barcode_match', $barcode)
                        ->whereNotNull('cod_supplier')
                        ->whereNotIn('cod_supplier', ['0', '', 'NULL'])
                        ->first();
                }

                $code = $nenaPs?->cod_supplier;
            }

            // 4. Fallback si no hay cod_supplier
            if (empty($code) || $code === '0' || $code === 0) {
                $code = $detail->productSupplier?->barcode_match 
                    ?? $detail->product?->barcode 
                    ?? (string) $detail->product_id;
            }
            $code = trim((string) $code);

            // Cantidad: garantizar siempre valor entero positivo
            $quantity = max(1, (int) round((float) ($detail->quantity ?? 1)));

            // Descripción (máximo 51 caracteres)
            $name = $detail->productSupplier?->name 
                ?? $detail->product?->name 
                ?? 'PRODUCTO SIN NOMBRE';
            $name = mb_substr(trim((string) $name), 0, 51, 'UTF-8');

            $lines[] = "D001 {$code}";
            $lines[] = "D002 {$quantity}";
            $lines[] = "D003 {$name}";
        }

        // Fin de línea CR+LF obligatorio por especificación
        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Conecta al servidor FTP de Dronena y sube el archivo {order_id}.txt al directorio del cliente.
     */
    public function sendOrderFtp(AutoOrder $autoOrder): array
    {
        $supplier = $autoOrder->supplier;
        if (!$supplier) {
            $supplier = Supplier::with('connections')->find($autoOrder->supplier_id);
        }

        if (!$supplier) {
            throw new Exception("No se encontró el proveedor asociado a la orden #{$autoOrder->id}");
        }

        // Buscar conexión FTP específica de Dronena
        $connection = $supplier->connections()
            ->where('type', 'ftp')
            ->first();

        if (!$connection) {
            // Buscar si hay una conexión FTP con host ftp.dronena.com o username D719
            $connection = SupplierConnection::where('supplier_id', $supplier->id)
                ->where(function ($q) {
                    $q->where('host', 'LIKE', '%ftp.dronena%')
                      ->orWhere(function ($sub) {
                          $sub->where('type', 'ftp')
                              ->where(function ($s) {
                                  $s->where('host', 'LIKE', '%nena%')
                                    ->orWhere('username', 'LIKE', '%D719%');
                              });
                      });
                })
                ->first();
        }

        if (!$connection) {
            // Fallback global a la conexión FTP configurada para Droguería Nena en el sistema
            $connection = SupplierConnection::where('type', 'ftp')
                ->where(function ($q) {
                    $q->where('host', 'LIKE', '%dronena%')
                      ->orWhere('host', 'LIKE', '%nena%')
                      ->orWhere('username', 'LIKE', '%D719%');
                })
                ->first();
        }

        if (!$connection) {
            throw new Exception("No se encontró una conexión FTP configurada para el proveedor {$supplier->name}");
        }

        // Resolver host/port/path desde tovaerp_master manteniendo credenciales del tenant
        app(SupplierConnectionService::class)->resolveEffectiveConnection($connection);

        $host = $connection->host ?: 'ftp.dronena.com';
        $port = (int) ($connection->port ?? 21);
        $user = trim((string) ($connection->username ?? ''));
        $pass = (string) FtpCrypt::decrypt($connection->password ?? '');

        if ($user === '' || trim($pass) === '') {
            throw new Exception("Faltan las credenciales FTP de Droguería Nena (usuario o contraseña vacíos).");
        }

        // Construir candidatos de carpeta remota priorizando el usuario autenticado
        $candidateDirs = $this->resolveCandidateDirectories($user, $connection->path);

        // Conectar al FTP
        $ftp = @ftp_connect($host, $port, 15);
        if ($ftp === false) {
            Log::error("[DRONENA EDI] Fallo ftp_connect a {$host}:{$port}");
            throw new Exception("No se pudo conectar al servidor FTP de Droguería Nena ({$host})");
        }

        $login = @ftp_login($ftp, $user, $pass);
        if ($login === false) {
            // Intentar SSL en caso de requerirlo
            @ftp_close($ftp);
            $sslFtp = @ftp_ssl_connect($host, $port, 15);
            if ($sslFtp !== false && @ftp_login($sslFtp, $user, $pass)) {
                $ftp = $sslFtp;
                $login = true;
            } else {
                if ($sslFtp !== false) {
                    @ftp_close($sslFtp);
                }
                throw new Exception("Error de autenticación FTP en Droguería Nena para el usuario '{$user}'.");
            }
        }

        // Priorizar modo pasivo para evitar bloqueos por NAT/firewall en ftp.dronena.com
        ftp_pasv($ftp, true);

        // Verificar qué directorio candidato existe realmente en el servidor FTP
        $remoteDir = null;
        foreach ($candidateDirs as $candidate) {
            $normalizedCandidate = '/' . ltrim($candidate, '/');
            if (@ftp_chdir($ftp, $normalizedCandidate)) {
                $remoteDir = ltrim($candidate, '/');
                break;
            }
        }

        if ($remoteDir === null) {
            @ftp_close($ftp);
            $tried = implode(', ', $candidateDirs);
            Log::error("[DRONENA EDI] No se encontró carpeta remota válida en FTP para el usuario '{$user}'. Intentadas: {$tried}");
            throw new Exception("No se encontró el directorio del cliente en el FTP de Droguería Nena para el usuario '{$user}' (rutas verificadas: {$tried}).");
        }

        // En Droguería Nena el archivo se nombra con el prefijo Factu seguido del ID del pedido (ej. Factu85.txt)
        $orderNumber = (string) $autoOrder->id;
        $fileName = "Factu{$orderNumber}.txt";
        $remoteFilePath = rtrim($remoteDir, '/') . '/' . $fileName;

        // Generar contenido plano
        $content = $this->generateOrderContent($autoOrder);

        // Crear archivo temporal
        $tempPath = tempnam(sys_get_temp_dir(), 'edi_dronena_');
        file_put_contents($tempPath, $content);

        // Subir vía FTP en modo BINARY dentro del directorio ya seleccionado con ftp_chdir
        $ftpError = null;
        set_error_handler(static function (int $errno, string $errstr) use (&$ftpError): bool {
            $ftpError = trim($errstr);
            return true;
        });

        try {
            $uploadSuccess = ftp_put($ftp, $fileName, $tempPath, FTP_BINARY);

            // Fallback con ruta completa si el servidor rechaza el nombre relativo
            if (!$uploadSuccess) {
                $uploadSuccess = ftp_put($ftp, '/' . ltrim($remoteFilePath, '/'), $tempPath, FTP_BINARY);
            }
        } finally {
            restore_error_handler();
            @unlink($tempPath);
            @ftp_close($ftp);
        }

        if (!$uploadSuccess) {
            $errorDetail = $ftpError ?: (error_get_last()['message'] ?? 'Desconocido');
            Log::error("[DRONENA EDI] Error subiendo {$remoteFilePath}", [
                'user' => $user,
                'error' => $errorDetail,
            ]);
            throw new Exception("No se pudo transferir el archivo de pedido {$fileName} al FTP de Droguería Nena ({$remoteFilePath}): {$errorDetail}");
        }

        Log::info("[DRONENA EDI] Pedido #{$autoOrder->id} enviado exitosamente a {$remoteFilePath}");

        return [
            'success' => true,
            'filename' => $fileName,
            'remote_path' => $remoteFilePath,
            'message' => "Pedido transmitido con éxito a Droguería Nena ({$fileName}).",
        ];
    }

    /**
     * Construye la lista ordenada de posibles directorios del cliente en el FTP de Droguería Nena.
     * Evita usar rutas heredadas de otros clientes (ej. Clientes/d719) cuando el usuario autenticado es distinto.
     *
     * @return array<int, string>
     */
    private function resolveCandidateDirectories(string $user, ?string $configuredPath): array
    {
        $candidates = [];
        $userLower = strtolower($user);
        $userBase = strtolower(explode('-', $user)[0]);

        if (!empty($configuredPath)) {
            $normalized = trim(str_replace('\\', '/', $configuredPath), '/');
            if ($normalized !== '') {
                $hasExtension = pathinfo($normalized, PATHINFO_EXTENSION) !== '';
                $configuredDir = $hasExtension ? dirname($normalized) : $normalized;

                if ($configuredDir !== '.' && $configuredDir !== '') {
                    $configuredFolder = strtolower(basename($configuredDir));
                    // Solo priorizar la ruta configurada si corresponde al mismo cliente que el usuario FTP
                    if (
                        $configuredFolder === $userLower
                        || $configuredFolder === $userBase
                        || str_starts_with($configuredFolder, $userBase . '-')
                    ) {
                        $candidates[] = $configuredDir;
                    }
                }
            }
        }

        // Priorizar carpeta con el nombre completo del usuario (ej. Clientes/d429-foraneo o Clientes/d719)
        $candidates[] = 'Clientes/' . $user;
        $candidates[] = 'Clientes/' . $userLower;
        $candidates[] = 'Clientes/' . strtoupper($user);

        // Fallback para clientes cuya carpeta omite el sufijo tras el guion (ej. Clientes/d719)
        if ($userBase !== $userLower) {
            $candidates[] = 'Clientes/' . $userBase;
            $candidates[] = 'Clientes/' . strtoupper($userBase);
        } else {
            // Fallback por si el usuario solo tiene el código pero la carpeta en FTP incluye -foraneo
            $candidates[] = 'Clientes/' . $userLower . '-foraneo';
        }

        return array_values(array_unique($candidates));
    }
}
