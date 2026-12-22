<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMasterContext
{
    /**
     * Garantiza que las rutas administrativas central/* solo puedan ejecutarse
     * desde un dominio central configurado o desde un Tenant Maestro (is_master = true).
     *
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (function_exists('tenancy') && tenancy()->initialized) {
            $isMaster = (bool) (tenancy()->tenant?->is_master ?? false);

            if (!$isMaster) {
                return response()->json([
                    'message' => 'Acceso denegado: esta operación está restringida al Tenant Maestro.',
                ], 403);
            }

            return $next($request);
        }

        $centralDomains = array_map(
            static fn (mixed $domain): string => strtolower(trim((string) $domain)),
            (array) config('tenancy.central_domains', ['127.0.0.1', 'localhost'])
        );
        $host = strtolower(trim($request->getHost()));

        if (!empty($centralDomains) && !in_array($host, $centralDomains, true)) {
            return response()->json([
                'message' => 'Acceso denegado: dominio no autorizado para operaciones centrales.',
            ], 403);
        }

        return $next($request);
    }
}
