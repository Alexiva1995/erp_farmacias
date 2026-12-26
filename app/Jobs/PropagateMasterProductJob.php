<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Catalog\MasterCatalogService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class PropagateMasterProductJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Cantidad de reintentos antes de marcar como fallido.
     */
    public int $tries = 3;

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public int $masterProductId,
        public array $attributes,
        public int $chunkSize = 25
    ) {}

    /**
     * Ejecuta la propagación controlada de atributos maestros hacia los tenants vinculados.
     */
    public function handle(MasterCatalogService $masterCatalogService): void
    {
        $masterCatalogService->propagateProductToTenantsSync(
            $this->masterProductId,
            $this->attributes,
            $this->chunkSize
        );
    }
}
