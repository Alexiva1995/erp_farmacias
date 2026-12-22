<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\QuotationStatus;
use App\Models\Quotation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuotationResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof QuotationStatus
            ? $this->status
            : (QuotationStatus::tryFrom((string) ($this->status ?? 'open')) ?? QuotationStatus::OPEN);

        return [
            'id'                  => $this->id,
            'currency'            => Quotation::normalizeCurrencyForApi($this->currency),
            'tax_exempt'          => (int) ($this->tax_exempt ?? 0),
            'vat'                 => (float) ($this->vat ?? 0),
            'total'               => (float) ($this->total ?? 0),
            'status'              => $status->value,
            'status_label'        => $status->label(),
            'status_color'        => $status->color(),
            'created_by'          => $this->created_by,
            'client_id'           => $this->client_id,
            'order_id'            => $this->order_id,
            'locked_by'           => $this->locked_by,
            'locked_by_user'      => $this->relationLoaded('lockedBy') && $this->lockedBy ? [
                'id'       => $this->lockedBy->id,
                'name'     => $this->lockedBy->name,
                'username' => $this->lockedBy->username,
            ] : null,
            'locked_at'           => $this->locked_at ? $this->locked_at->toDateTimeString() : null,
            'completed_at'        => $this->completed_at ? $this->completed_at->toDateTimeString() : null,
            'cancelled_at'        => $this->cancelled_at ? $this->cancelled_at->toDateTimeString() : null,
            'parent_quotation_id' => $this->parent_quotation_id,
            'notes'               => $this->notes,
            'products_count'      => isset($this->products_count)
                ? (int) $this->products_count
                : ($this->relationLoaded('products') ? $this->products->count() : 0),
            'client'              => $this->relationLoaded('client') && $this->client ? [
                'id'             => $this->client->id,
                'name'           => $this->client->name,
                'last_name'      => $this->client->last_name ?? null,
                'identification' => $this->client->identification,
                'phone'          => $this->client->phone ?? null,
                'email'          => $this->client->email ?? null,
            ] : null,
            'creator'             => $this->relationLoaded('creator') && $this->creator ? [
                'id'       => $this->creator->id,
                'name'     => $this->creator->name,
                'username' => $this->creator->username,
            ] : null,
            'products'            => $this->relationLoaded('products') ? QuotationProductResource::collection($this->products) : [],
            'created_at'          => $this->created_at ? $this->created_at->toDateTimeString() : null,
        ];
    }
}
