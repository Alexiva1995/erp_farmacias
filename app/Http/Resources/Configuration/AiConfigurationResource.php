<?php

declare(strict_types=1);

namespace App\Http\Resources\Configuration;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AiConfigurationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'connection' => $this->resource['connection'] ?? null,
            'gemini_enabled' => (bool) ($this->resource['gemini_enabled'] ?? true),
            'has_api_key' => (bool) ($this->resource['has_api_key'] ?? false),
            'api_key_masked' => $this->resource['api_key_masked'] ?? null,
            'has_backup_api_key' => (bool) ($this->resource['has_backup_api_key'] ?? false),
            'backup_api_key_masked' => $this->resource['backup_api_key_masked'] ?? null,
            'gemini_strategy' => $this->resource['gemini_strategy'] ?? 'cost_first',
            'gemini_model_priority' => $this->resource['gemini_model_priority'] ?? [],
            'gemini_disabled_models' => $this->resource['gemini_disabled_models'] ?? [],
            'gemini_last_tested_at' => $this->resource['gemini_last_tested_at'] ?? null,
            'gemini_last_status' => $this->resource['gemini_last_status'] ?? null,
            'models' => $this->resource['models'] ?? [],
        ];
    }
}
