<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyMasterCatalogToken
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $expectedSecret = config('catalog.master_secret');

        // En producción aplicar fail-closed si no está configurado el secreto
        if (empty($expectedSecret)) {
            if (app()->environment('production')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Acceso denegado al Catálogo Maestro. Secreto de API no configurado en producción.',
                ], 403);
            }

            return $next($request);
        }

        $providedKey = $request->header('X-Master-Key')
            ?? $request->bearerToken()
            ?? $request->query('api_key');

        // En producción rechazar explícitamente tokens vacíos o malformados con 403
        if (!is_string($providedKey) || trim($providedKey) === '' || preg_match('/\s/', $providedKey) === 1) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso no autorizado al Catálogo Maestro. Clave de API vacía o malformada.',
            ], app()->environment('production') ? 403 : 401);
        }

        if (!hash_equals((string) $expectedSecret, $providedKey)) {
            return response()->json([
                'success' => false,
                'message' => 'Acceso no autorizado al Catálogo Maestro. Clave de API inválida o ausente.',
            ], 401);
        }

        return $next($request);
    }
}
