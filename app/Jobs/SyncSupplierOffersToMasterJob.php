<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Catalog\MasterCatalogSupplierService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SyncSupplierOffersToMasterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 180;

    /**
     * @param array<int, string> $catalogFormats
     */
    public function __construct(
        private readonly int $localSupplierId,
        private readonly array $catalogFormats,
        private readonly string $catalogDate,
        private readonly string $sourceBranch,
        private readonly ?string $tenantId = null
    ) {
    }

    public function handle(MasterCatalogSupplierService $supplierService): void
    {
        if (empty($this->catalogFormats)) {
            return;
        }

        $tenancyInitialized = false;

        try {
            if ($this->tenantId !== null && function_exists('tenancy') && class_exists(Tenant::class)) {
                $tenant = Tenant::find($this->tenantId);
                if ($tenant) {
                    tenancy()->initialize($tenant);
                    $tenancyInitialized = true;
                }
            }

            $sourceConn = DB::getDefaultConnection();

            foreach (array_unique($this->catalogFormats) as $format) {
                $formatName = trim((string) $format) !== '' ? trim((string) $format) : 'primary';

                $supplierService->syncSupplierFormatFromConnection(
                    sourceConn: $sourceConn,
                    localSupplierId: $this->localSupplierId,
                    format: $formatName,
                    sourceBranch: $this->sourceBranch,
                    forcedCatalogDate: $this->catalogDate,
                    force: false
                );
            }
        } catch (Throwable $e) {
            Log::warning('SyncSupplierOffersToMasterJob: error sincronizando ofertas al Master', [
                'supplier_id' => $this->localSupplierId,
                'tenant_id' => $this->tenantId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            if ($tenancyInitialized && function_exists('tenancy')) {
                tenancy()->end();
            }
        }
    }
}
