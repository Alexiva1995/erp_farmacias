<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Growth\McpUrlValidator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Regla de validación anti-SSRF para URLs de servidor MCP.
 */
class SafeMcpUrl implements ValidationRule
{
    public function __construct(
        protected ?McpUrlValidator $validator = null
    ) {
    }

    /**
     * Ejecuta la validación anti-SSRF sobre el atributo recibido.
     *
     * @param Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || trim((string) $value) === '') {
            return;
        }

        $validator = $this->validator ?? app(McpUrlValidator::class);
        $error = $validator->validate((string) $value);

        if ($error !== null) {
            $fail($error);
        }
    }
}
