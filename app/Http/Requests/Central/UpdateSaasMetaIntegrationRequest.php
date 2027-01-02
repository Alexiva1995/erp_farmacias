<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Rules\SafeMcpUrl;
use Illuminate\Foundation\Http\FormRequest;

class UpdateSaasMetaIntegrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para actualizar credenciales y ajustes de Meta Ads & MCP.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:120'],
            'meta_ads_enabled' => ['required', 'boolean'],
            'ad_account_id' => ['nullable', 'string', 'max:64', 'regex:/^(act_)?\d+$/'],
            'access_token' => ['nullable', 'string', 'max:2048'],
            'clear_access_token' => ['nullable', 'boolean'],
            'api_version' => ['nullable', 'string', 'max:16', 'regex:/^v\d+\.\d+$/'],
            'mcp_enabled' => ['required', 'boolean'],
            'mcp_server_url' => ['nullable', 'string', 'max:512', new SafeMcpUrl()],
            'mcp_auth_token' => ['nullable', 'string', 'max:2048'],
            'clear_mcp_auth_token' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Mensajes descriptivos en español para errores de validación.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ad_account_id.regex' => 'El Ad Account ID debe tener formato act_123456789012 o solo dígitos.',
            'api_version.regex' => 'La versión de Meta Graph API debe tener formato v21.0.',
        ];
    }
}
