<?php

declare(strict_types=1);

namespace App\Http\Resources\Configuration;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso API para previsualización, búsqueda y ejecución de importación de facturas en JSON.
 */
class InvoicesJsonImportResource extends JsonResource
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
            'invoices' => $this->resource['invoices'] ?? null,
            'suppliers' => $this->resource['suppliers'] ?? null,
            'products' => $this->resource['products'] ?? null,
            'lookup' => $this->resource['lookup'] ?? null,
            'stats' => $this->resource['stats'] ?? null,
            'created_invoices' => $this->resource['created_invoices'] ?? null,
            'warnings' => $this->resource['warnings'] ?? [],
            'ai_warnings' => $this->resource['ai_warnings'] ?? [],
            'model_used' => $this->resource['model_used'] ?? null,
            'temp_documents' => $this->resource['temp_documents'] ?? null,
        ];
    }
}
