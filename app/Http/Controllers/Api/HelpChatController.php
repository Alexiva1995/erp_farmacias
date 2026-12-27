<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\HelpChat\AskHelpChatRequest;
use App\Http\Resources\HelpChatResponseResource;
use App\Services\HelpChat\HelpChatService;

class HelpChatController extends Controller
{
    public function __construct(
        private readonly HelpChatService $helpChatService
    ) {}

    /**
     * Responde preguntas de ayuda contextual basadas exclusivamente en la guía Markdown de la ruta actual.
     */
    public function ask(AskHelpChatRequest $request): HelpChatResponseResource
    {
        $validated = $request->validated();

        $response = $this->helpChatService->ask(
            route: (string) $validated['route'],
            message: (string) $validated['message'],
            vertical: isset($validated['vertical']) ? (string) $validated['vertical'] : null,
            history: (array) ($validated['history'] ?? [])
        );

        return new HelpChatResponseResource($response);
    }
}
