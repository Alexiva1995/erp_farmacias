<?php

declare(strict_types=1);

namespace App\Http\Requests\HelpChat;

use Illuminate\Foundation\Http\FormRequest;

class AskHelpChatRequest extends FormRequest
{
    /**
     * Determina si el usuario autenticado está autorizado a realizar esta solicitud.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Reglas de validación para la consulta al chat de ayuda contextual.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'route' => ['required', 'string', 'max:255'],
            'message' => ['required', 'string', 'min:1', 'max:600'],
            'vertical' => ['nullable', 'string', 'in:pharmacy,restaurant,minimarket,saas_admin,sports_rental'],
            'history' => ['nullable', 'array', 'max:6'],
            'history.*.role' => ['required', 'string', 'in:user,assistant'],
            'history.*.content' => ['required', 'string', 'max:1000'],
        ];
    }

    /**
     * Mensajes de validación en español.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'route.required' => 'La ruta actual es obligatoria.',
            'message.required' => 'Escribe una pregunta para el asistente.',
            'message.max' => 'La pregunta no puede superar los 600 caracteres.',
            'vertical.in' => 'La vertical indicada no es válida.',
            'history.max' => 'El historial no puede contener más de 6 mensajes.',
            'history.*.role.in' => 'El rol del historial debe ser user o assistant.',
            'history.*.content.max' => 'Cada mensaje del historial no puede superar los 1000 caracteres.',
        ];
    }
}
