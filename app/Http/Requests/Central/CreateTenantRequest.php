<?php

declare(strict_types=1);

namespace App\Http\Requests\Central;

use App\Enums\BusinessVerticalEnum;
use App\Models\Tenant;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class CreateTenantRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $customKeys = [];
        try {
            $customPresets = app(\App\Contracts\VerticalPresetServiceInterface::class)->getCustomPresets();
            $customKeys = array_keys($customPresets);
        } catch (\Throwable) {
            $customKeys = [];
        }

        $allowedVerticals = array_unique(array_merge(BusinessVerticalEnum::values(), $customKeys));

        $centralConn = (string) config('tenancy.database.central_connection', config('database.default'));

        $tenantIdRules = [
            'required',
            'string',
            'min:3',
            'max:50',
            'regex:/^[a-z0-9_-]+$/',
        ];

        // Solo exigir unicidad cuando el usuario no ha confirmado sobrescribir una instancia existente
        if (!$this->boolean('overwrite')) {
            $tenantIdRules[] = Rule::unique("{$centralConn}.tenants", 'id')->whereNull('deleted_at');
        }

        return [
            'tenant_id' => $tenantIdRules,
            'overwrite' => ['nullable', 'boolean'],
            'company_name' => ['required', 'string', 'max:150'],
            'admin_name' => ['nullable', 'string', 'max:100'],
            'admin_email' => ['nullable', 'email', 'max:150'],
            'password' => ['nullable', 'string', 'min:6', 'max:100'],
            'domain' => ['nullable', 'string', 'max:100'],
            'vertical' => [
                'nullable',
                'string',
                Rule::in($allowedVerticals),
            ],
            'plan' => ['nullable', 'string', 'max:50'],
            'billing_cycle' => ['nullable', 'string', 'in:monthly,quarterly,semiannual,annual,lifetime'],
            'status' => ['nullable', 'string', 'in:trial,active,grace,past_due,suspended,cancelled'],
            'monthly_price' => ['nullable', 'numeric', 'min:0'],
            'starts_at' => ['nullable', 'date'],
            'start_date' => ['nullable', 'date'],
            'billing_date' => ['nullable', 'date'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'seller_id' => ['nullable', 'integer', Rule::exists("{$centralConn}.saas_sellers", 'id')->whereNull('deleted_at')],
            'seller_name' => ['nullable', 'string', 'max:100'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'max_branches' => ['nullable', 'integer', 'min:1', 'max:500'],
            'can_create_branches' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * Nombres de atributos personalizados.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tenant_id' => 'identificador o subdominio',
            'company_name' => 'nombre del negocio',
            'admin_name' => 'nombre del administrador',
            'admin_email' => 'correo electrónico',
            'password' => 'contraseña',
            'vertical' => 'vertical de negocio',
            'seller_id' => 'vendedor o asesor',
        ];
    }

    /**
     * Indica al frontend cuando el conflicto de unicidad corresponde a un tenant no maestro sobrescribible.
     */
    protected function failedValidation(Validator $validator): void
    {
        $tenantId = (string) $this->input('tenant_id', '');
        $failedRules = $validator->failed();

        if (
            $tenantId !== ''
            && !$this->boolean('overwrite')
            && isset($failedRules['tenant_id']['Unique'])
        ) {
            $existing = Tenant::withTrashed()->find($tenantId);
            if ($existing && !$existing->isMaster()) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Ya existe una empresa registrada con este identificador o subdominio.',
                    'errors' => $validator->errors(),
                    'can_overwrite' => true,
                    'existing_tenant' => [
                        'id' => $existing->id,
                        'company_name' => $existing->company_name,
                        'deleted_at' => $existing->deleted_at?->toIso8601String(),
                    ],
                ], 422));
            }
        }

        parent::failedValidation($validator);
    }
}
