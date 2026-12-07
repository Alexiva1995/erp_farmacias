<?php

declare(strict_types=1);

namespace App\Http\Resources\Suppliers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DronenaApiResponseResource extends JsonResource
{
    /**
     * Transforma la respuesta estandarizada de la API de Droguería Nena.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payload = is_array($this->resource) ? $this->resource : ['data' => $this->resource];

        return [
            'success' => (bool) ($payload['success'] ?? true),
            'message' => (string) ($payload['message'] ?? 'Operación completada.'),
            'data' => $payload['data'] ?? null,
        ];
    }
}
