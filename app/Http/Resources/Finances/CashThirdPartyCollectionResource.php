<?php

declare(strict_types=1);

namespace App\Http\Resources\Finances;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CashThirdPartyCollectionResource extends JsonResource
{
    /**
     * Transforma el recaudo de terceros en un arreglo para la API.
     *
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'cash_closing_id' => $this->cash_closing_id,
            'provider' => $this->provider,
            'reference' => $this->reference,
            'currency' => $this->currency,
            'payment_method' => $this->payment_method,
            'amount' => (float) $this->amount,
            'notes' => $this->notes,
            'collected_at' => $this->collected_at?->toDateTimeString(),
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->id,
                'username' => $this->user->username,
            ]),
        ];
    }
}
