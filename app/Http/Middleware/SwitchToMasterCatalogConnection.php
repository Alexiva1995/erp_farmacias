<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

class SwitchToMasterCatalogConnection
{
    /**
     * Núcleo mínimo requerido en tovaerp_master para el catálogo maestro y las
     * vistas administrativas de Productos, Laboratorios, Grupos y Proveedores.
     * No incluye tablas operativas de tenant (lotes, facturas, órdenes, movimientos).
     */
    private const REQUIRED_TABLES = [
        'general_settings',
        'exchange_rates',
        'groups_laboratories',
        'laboratories',
        'categories',
        'origins',
        'groups_products',
        'suppliers',
        'supplier_connections',
        'products',
        'product_variants',
    ];

    /**
     * Rutas operativas de tenant que nunca deben ejecutarse contra tovaerp_master,
     * aunque el frontend envíe X-Master-Catalog-Context: 1 desde /master/*.
     */
    private const TENANT_ONLY_PATH_PATTERNS = [
        'api/tpv',
        'api/tpv/*',
        'api/dashboard',
        'api/dashboard/*',
        'api/orders',
        'api/orders/*',
        'api/quotations',
        'api/quotations/*',
        'api/invoices',
        'api/invoices/*',
        'api/inventory',
        'api/inventory/*',
        'api/cash-closings',
        'api/cash-closings/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->header('X-Master-Catalog-Context') !== '1'
            || $request->is(...self::TENANT_ONLY_PATH_PATTERNS)
        ) {
            return $next($request);
        }

        // Exigir contexto maestro (is_master === true) o dominio central antes de conmutar a master_catalog o propagar cambios
        return app(EnsureMasterContext::class)->handle($request, function (Request $req) use ($next): Response {
            return $this->handleMasterCatalogRequest($req, $next);
        });
    }

    /**
     * Ejecuta la solicitud bajo la conexión master_catalog una vez verificado el contexto maestro.
     */
    protected function handleMasterCatalogRequest(Request $request, Closure $next): Response
    {
        // 1. Pre-cargar y fijar el usuario autenticado en memoria usando la conexión original (antes de cambiar a master_catalog)
        $previousConnection = DB::getDefaultConnection();

        try {
            $user = Auth::guard('sanctum')->user() ?? Auth::guard('web')->user() ?? $request->user();
            if ($user) {
                if (method_exists($user, 'loadMissing')) {
                    $user->loadMissing('role');
                }
                Auth::guard('sanctum')->setUser($user);
                Auth::guard('web')->setUser($user);
                Auth::setUser($user);
                $request->setUserResolver(fn () => $user);
            }
        } catch (\Throwable $e) {
            Log::warning('Error pre-resolviendo usuario antes de SwitchToMasterCatalogConnection: ' . $e->getMessage());
        }

        // 2. Asegurar conectividad a master_catalog (sin fallback silencioso hacia la BD del tenant/central)
        if (!$this->ensureMasterCatalogConnected($previousConnection)) {
            return response()->json([
                'message' => 'Catálogo Maestro no disponible. No se permite ejecutar operaciones maestras sobre la base local.',
            ], 503);
        }

        // 3. Asegurar que las tablas auxiliares existan en tovaerp_master
        $this->ensureMasterSchemaReady($previousConnection);

        // 4. Cambiar conexión por defecto a master_catalog durante la ejecución del controlador
        app()->instance('master_catalog.auth_connection', $previousConnection);
        DB::setDefaultConnection('master_catalog');

        try {
            /** @var Response $response */
            $response = $next($request);
        } finally {
            DB::setDefaultConnection($previousConnection);
            app()->forgetInstance('master_catalog.auth_connection');
        }

        // 5. Si fue una operación de escritura exitosa en Master, propagar cambios a los tenants
        if (
            in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            && $response->getStatusCode() >= 200
            && $response->getStatusCode() < 300
        ) {
            $this->propagateMasterChanges($request);
        }

        return $response;
    }

    /**
     * Verifica la conexión a master_catalog; si falla, intenta opcionalmente con
     * credenciales de archivos .env externos declarados en config('catalog.sibling_envs').
     */
    protected function ensureMasterCatalogConnected(string $fallbackConn): bool
    {
        try {
            DB::connection('master_catalog')->getPdo();
            return true;
        } catch (\Throwable) {
            $siblingEnvs = array_values(array_filter(
                (array) config('catalog.sibling_envs', []),
                static fn (mixed $path): bool => is_string($path) && trim($path) !== ''
            ));

            foreach ($siblingEnvs as $envPath) {
                if (!is_readable($envPath)) {
                    continue;
                }
                $user = null;
                $pass = null;
                $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
                foreach ($lines as $line) {
                    if (str_starts_with(trim($line), 'DB_USERNAME=')) {
                        $user = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                    }
                    if (str_starts_with(trim($line), 'DB_PASSWORD=')) {
                        $pass = trim(explode('=', $line, 2)[1] ?? '', " \t\n\r\0\x0B\"'");
                    }
                }

                if ($user) {
                    try {
                        $cfg = config('database.connections.master_catalog');
                        $cfg['username'] = $user;
                        $cfg['password'] = $pass ?? '';
                        config(['database.connections.master_catalog' => $cfg]);
                        DB::purge('master_catalog');
                        DB::connection('master_catalog')->getPdo();
                        return true;
                    } catch (\Throwable) {
                        // Continuar intentando
                    }
                }
            }
        }

        return false;
    }

    /**
     * Clona la estructura de tablas relacionales vacías si aún no existen en tovaerp_master.
     */
    protected function ensureMasterSchemaReady(string $sourceConn): void
    {
        $cacheKey = 'master_catalog_aux_tables_ready_v5';
        if (Cache::get($cacheKey) === true) {
            return;
        }

        try {
            $masterTables = array_map(
                fn ($t) => array_values((array) $t)[0],
                DB::connection('master_catalog')->select('SHOW TABLES')
            );
            $masterTableSet = array_flip($masterTables);

            $sourceTables = array_map(
                fn ($t) => array_values((array) $t)[0],
                DB::connection($sourceConn)->select('SHOW TABLES')
            );
            $sourceTableSet = array_flip($sourceTables);

            DB::connection('master_catalog')->statement('SET FOREIGN_KEY_CHECKS=0;');

            foreach (self::REQUIRED_TABLES as $table) {
                if (!isset($masterTableSet[$table]) && isset($sourceTableSet[$table])) {
                    $createSql = DB::connection($sourceConn)->select("SHOW CREATE TABLE `{$table}`");
                    $prop = 'Create Table';
                    $ddl = $createSql[0]->$prop ?? null;
                    if ($ddl) {
                        // Remover cláusulas FOREIGN KEY para que las tablas auxiliares no fallen por orden de creación
                        $lines = explode("\n", $ddl);
                        $cleanLines = array_filter($lines, fn ($l) => !str_contains($l, 'CONSTRAINT ') && !str_contains($l, 'FOREIGN KEY'));
                        $cleanDdl = implode("\n", $cleanLines);
                        // Limpiar coma colgante antes del cierre de paréntesis
                        $cleanDdl = preg_replace('/,\s*\n(\)\s*ENGINE=)/', "\n$1", $cleanDdl) ?? $ddl;

                        try {
                            DB::connection('master_catalog')->statement($cleanDdl);
                        } catch (\Throwable) {
                            DB::connection('master_catalog')->statement($ddl);
                        }
                    }
                }
            }

            DB::connection('master_catalog')->statement('SET FOREIGN_KEY_CHECKS=1;');

            // Asegurar columnas recientes en product_variants dentro de tovaerp_master (ej. deleted_at para SoftDeletes)
            $masterSchema = \Illuminate\Support\Facades\Schema::connection('master_catalog');
            if ($masterSchema->hasTable('product_variants')) {
                $missingDeletedAt = !$masterSchema->hasColumn('product_variants', 'deleted_at');
                $missingBarcode = !$masterSchema->hasColumn('product_variants', 'barcode');
                $missingIsActive = !$masterSchema->hasColumn('product_variants', 'is_active');

                if ($missingDeletedAt || $missingBarcode || $missingIsActive) {
                    $masterSchema->table('product_variants', function (\Illuminate\Database\Schema\Blueprint $table) use ($missingDeletedAt, $missingBarcode, $missingIsActive) {
                        if ($missingBarcode) {
                            $table->string('barcode')->nullable()->after('sku');
                            $table->index('barcode', 'product_variants_barcode_index');
                        }
                        if ($missingIsActive) {
                            $table->boolean('is_active')->default(true)->after('stock');
                        }
                        if ($missingDeletedAt) {
                            $table->softDeletes();
                        }
                    });
                }
            }

            Cache::put($cacheKey, true, now()->addHours(12));
        } catch (\Throwable $e) {
            Log::warning('Aviso verificando esquema auxiliar en tovaerp_master: ' . $e->getMessage());
        }
    }

    /**
     * Propaga automáticamente hacia los tenants las modificaciones hechas en las vistas MASTER.
     */
    protected function propagateMasterChanges(Request $request): void
    {
        $path = strtolower($request->path());

        // La ruta de fusión de laboratorios ya sincroniza y elimina directamente en todas las bases
        if (str_contains($path, '/merge')) {
            return;
        }

        try {
            if (str_contains($path, 'laboratories')) {
                app(\App\Services\Tenancy\LaboratorySyncService::class)->syncAllTenants();
            } elseif (str_contains($path, 'groups')) {
                app(\App\Services\Tenancy\GroupSyncService::class)->syncAllTenants();
            } elseif (str_contains($path, 'categories')) {
                app(\App\Services\Tenancy\CategorySyncService::class)->syncAllTenants();
            } elseif (str_contains($path, 'suppliers')) {
                // Proveedores aislados por tenant: no propagar automáticamente a otros tenants
            }
        } catch (\Throwable $e) {
            Log::warning('Aviso al propagar cambio del Master a tenants: ' . $e->getMessage());
        }
    }
}
