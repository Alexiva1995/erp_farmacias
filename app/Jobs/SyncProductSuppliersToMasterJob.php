<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Catalog\SyncProductSuppliersToMasterService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncProductSuppliersToMasterJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;

    /**
     * @param array<int, array{barcode: string, name: string, laboratory: ?string, active_ingredient: ?string}> $items
     */
    public function __construct(
        private readonly array $items
    ) {
    }

    public function handle(SyncProductSuppliersToMasterService $syncService): void
    {
        if (empty($this->items)) {
            return;
        }

        $syncService->syncBatch($this->items);
    }
}
