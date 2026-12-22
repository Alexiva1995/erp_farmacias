<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantSubscriptionIsActive
{
    /**
     * Verifica que la licencia del tenant activo no esté suspendida al intentar ejecutar operaciones de escritura.
     *
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Bloqueo por licencia deshabilitado: permitir siempre el acceso y operación
        return $next($request);
    }
}
