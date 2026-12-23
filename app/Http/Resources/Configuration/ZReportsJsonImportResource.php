<?php

declare(strict_types=1);

namespace App\Http\Resources\Configuration;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso API para respuestas de previsualización e importación de Reportes Z y Libros de Ventas en JSON.
 */
class ZReportsJsonImportResource extends JsonResource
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
            'books' => $this->resource['books'] ?? [],
            'warnings' => $this->resource['warnings'] ?? [],
            'stats' => $this->resource['stats'] ?? null,
        ];
    }
}
