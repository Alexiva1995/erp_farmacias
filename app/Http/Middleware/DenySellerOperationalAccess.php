<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\RoleEnum;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DenySellerOperationalAccess
{
    /**
     * Rutas permitidas para un usuario ASESOR_COMERCIAL dentro del contexto Maestro.
     *
     * @var array<int, string>
     */
    protected array $allowedPatterns = [
        'api/user',
        'api/user/config',
        'api/user/ui-preferences',
        'api/logout',
        'api/general-settings',
        'api/central/saas/sellers/me',
        'api/central/saas/sellers/me/*',
        'api/central/saas/sellers/compensation-rules',
        'api/central/saas/roadmaps',
        'api/central/saas/roadmaps/*',
        'api/central/saas/leads',
        'api/central/saas/leads/*',
        'api/central/saas/sales-scripts',
        'api/central/saas/sales-scripts/*',
    ];

    /**
     * Bloquea el acceso de ASESOR_COMERCIAL a rutas operativas del ERP del Tenant Maestro.
     *
     * @param \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response) $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user || (int) ($user->role_id ?? 0) !== RoleEnum::ASESOR_COMERCIAL->value) {
            return $next($request);
        }

        $isMasterContext = !function_exists('tenancy')
            || !tenancy()->initialized
            || (bool) (tenancy()->tenant?->is_master ?? false);

        if (!$isMasterContext) {
            return $next($request);
        }

        $path = ltrim($request->path(), '/');
        foreach ($this->allowedPatterns as $pattern) {
            if ($request->is($pattern) || $path === $pattern) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => 'Acceso denegado: tu rol de Asesor Comercial solo tiene acceso al Portal de Vendedores.',
        ], 403);
    }
}
