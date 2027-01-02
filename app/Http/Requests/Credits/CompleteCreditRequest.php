<?php

namespace App\Http\Requests\Credits;

use Illuminate\Foundation\Http\FormRequest;

class CompleteCreditRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'clientId' => ['required', 'integer', 'exists:clients,id'],
            'credit_ids' => ['nullable', 'array'],
            'credit_ids.*' => ['integer', 'exists:credits,id'],
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.method' => ['required', 'string'],
            'payments.*.amount' => ['required', 'numeric', 'gt:0'],
            'payments.*.currency' => ['nullable', 'string'],
            'payments.*.reference' => ['nullable', 'string'],
            'changeAmount' => ['nullable', 'numeric', 'min:0'],
            'changeAmountUSD' => ['nullable', 'numeric', 'min:0'],
            'change_delivered_usd' => ['nullable', 'numeric', 'min:0'],
            'change_delivered_cop' => ['nullable', 'numeric', 'min:0'],
            'change_delivered_bs' => ['nullable', 'numeric', 'min:0'],
            'change_rounding_surplus_usd' => ['nullable', 'numeric', 'min:0'],
            'manual_change_entry' => ['nullable', 'boolean'],
            'change_currency_mode' => ['nullable', 'string', 'in:COP,BS,USD,MIXED'],
        ];
    }
}
