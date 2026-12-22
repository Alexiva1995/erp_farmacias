<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Stancl\Tenancy\Database\Models\Domain;
use Symfony\Component\HttpFoundation\Response;

class InitializeTenancyIfTenantDomain
{
    /**
     * Maneja la petición entrante para inicializar Tenancy solo si el dominio corresponde a un tenant.
     *
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // 0. Si el paquete Tenancy no está cargado o no existe tenancy(), continuar en modo estándar
        if (!class_exists(Domain::class) || !function_exists('tenancy')) {
            return $next($request);
        }

        $host = $request->getHost();
        $centralDomains = config('tenancy.central_domains', ['127.0.0.1', 'localhost', 'victoriadoreshop.com', 'www.victoriadoreshop.com']);

        // 1. Si es un dominio central, continuar en contexto central sin alterar nada
        if (in_array($host, $centralDomains, true)) {
            return $next($request);
        }

        // 2. Si la tabla domains no existe en la BD actual, no es un entorno tenant
        try {
            if (!\Illuminate\Support\Facades\Schema::hasTable('domains')) {
                return $next($request);
            }
        } catch (\Throwable) {
            return $next($request);
        }

        try {
            $subdomain = explode('.', $host)[0];
            $subdomainUnderscore = str_replace('-', '_', $subdomain);
            $subdomainDash = str_replace('_', '-', $subdomain);
            $tenant = null;

            // 1. Buscar en tabla Domain
            $domainRecord = Domain::where('domain', $host)
                ->orWhere('domain', $subdomain)
                ->orWhere('tenant_id', $subdomain)
                ->orWhere('tenant_id', $subdomainUnderscore)
                ->orWhere('tenant_id', $subdomainDash)
                ->first();

            if ($domainRecord && $domainRecord->tenant) {
                $tenant = $domainRecord->tenant;
            }

            // 2. Buscar directamente en tabla Tenant
            if (!$tenant) {
                $tenant = \App\Models\Tenant::find($subdomain)
                    ?? \App\Models\Tenant::find($subdomainUnderscore)
                    ?? \App\Models\Tenant::find($subdomainDash)
                    ?? \App\Models\Tenant::find($host);
            }

            // 3. Auto-conciliar solo si la BD física del tenant ya existe en MySQL (creada desde otra instancia central)
            if (
                !$tenant
                && $subdomain !== 'www'
                && !empty($subdomain)
                && in_array(\Illuminate\Support\Facades\DB::getDriverName(), ['mysql', 'mariadb'], true)
            ) {
                $prefix = (string) config('tenancy.database.prefix', 'tovaerp_tenant_');
                $suffix = (string) config('tenancy.database.suffix', '');
                $candidates = array_values(array_unique(array_filter([
                    $subdomain,
                    $subdomainUnderscore,
                    $subdomainDash,
                ])));

                foreach ($candidates as $candidateId) {
                    $candidateDb = $prefix . $candidateId . $suffix;
                    $exists = \Illuminate\Support\Facades\DB::selectOne(
                        'SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?',
                        [$candidateDb]
                    );

                    if ($exists) {
                        $tenant = \App\Models\Tenant::withoutEvents(function () use ($candidateId) {
                            return \App\Models\Tenant::firstOrCreate(
                                ['id' => $candidateId],
                                [
                                    'company_name' => ucwords(str_replace(['-', '_'], ' ', $candidateId)),
                                    'is_master' => false,
                                ]
                            );
                        });
                        Domain::firstOrCreate(['domain' => $host], ['tenant_id' => $tenant->id]);
                        break;
                    }
                }
            }

            if ($tenant) {
                tenancy()->initialize($tenant);

                // Garantizar que Sanctum reconozca este dominio/subdominio como stateful para cookies de sesión
                $currentStateful = config('sanctum.stateful', []);
                if (!in_array($host, $currentStateful, true)) {
                    config(['sanctum.stateful' => array_merge($currentStateful, [$host, "{$host}:*"])]);
                }
            } else {
                // Rechazar subdominios desconocidos para evitar aprovisionamiento accidental por bots o escáneres
                if (!filter_var($host, FILTER_VALIDATE_IP)) {
                    abort(404, 'Empresa o subdominio no encontrado.');
                }
            }
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error("[InitializeTenancyIfTenantDomain] Error: " . $e->getMessage());
        }

        return $next($request);
    }
}
