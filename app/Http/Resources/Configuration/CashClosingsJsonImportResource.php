<?php

declare(strict_types=1);

namespace App\Http\Resources\Configuration;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso API para respuestas de previsualización e importación de cierres de caja en JSON.
 */
class CashClosingsJsonImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'message' => $this->resource['message'] ?? null,
            'dry_run' => (bool) ($this->resource['dry_run'] ?? false),
            'summary' => $this->resource['summary'] ?? null,
            'warnings' => $this->resource['warnings'] ?? [],
            'sample_rows' => $this->resource['sample_rows'] ?? [],
            'stats' => $this->resource['stats'] ?? null,
            'sellers' => $this->resource['sellers'] ?? null,
            'default_seller_id' => $this->resource['default_seller_id'] ?? null,
        ];
    }
}
