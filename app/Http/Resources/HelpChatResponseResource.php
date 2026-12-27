<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class HelpChatResponseResource extends JsonResource
{
    /**
     * Desactiva la envoltura "data" para devolver la estructura JSON plana esperada por el widget.
     *
     * @var string|null
     */
    public static $wrap = null;

    /**
     * Transforma la respuesta del servicio de ayuda en un arreglo JSON estructurado.
     *
     * @return array{reply: string, escalate_to_support: bool, support_url: string|null, view_title: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'reply' => (string) ($this->resource['reply'] ?? ''),
            'escalate_to_support' => (bool) ($this->resource['escalate_to_support'] ?? false),
            'support_url' => isset($this->resource['support_url']) && $this->resource['support_url'] !== ''
                ? (string) $this->resource['support_url']
                : null,
            'view_title' => (string) ($this->resource['view_title'] ?? 'Ayuda de Tova ERP'),
        ];
    }
}
