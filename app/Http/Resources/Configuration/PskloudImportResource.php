<?php

declare(strict_types=1);

namespace App\Http\Resources\Configuration;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso API para respuestas de previsualización e importación PSKloud.
 */
class PskloudImportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'message' => $this->resource['message'] ?? null,
            'dry_run' => (bool) ($this->resource['dry_run'] ?? false),
            'manifest' => $this->resource['manifest'] ?? null,
            'audit_report' => $this->resource['audit_report'] ?? null,
            'stats' => $this->resource['stats'] ?? null,
        ];
    }
}
