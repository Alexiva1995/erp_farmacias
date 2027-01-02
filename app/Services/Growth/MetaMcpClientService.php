<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Data\Growth\MetaIntegrationCredentials;
use App\Models\SaasMetaIntegration;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MetaMcpClientService
{
    public function __construct(
        protected McpUrlValidator $urlValidator
    ) {
    }

    /**
     * Invoca una herramienta de solo lectura en el servidor Meta MCP usando credenciales inyectadas.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function callReadOnlyTool(
        MetaIntegrationCredentials|SaasMetaIntegration $integration,
        string $toolName,
        array $arguments = []
    ): array {
        $credentials = $integration instanceof SaasMetaIntegration
            ? $integration->toCredentials()
            : $integration;

        if (!$credentials->mcpEnabled) {
            return [
                'status' => 'disabled',
                'tool' => $toolName,
                'result' => null,
                'message' => 'El cliente Meta MCP está deshabilitado en la configuración.',
            ];
        }

        $allowedTools = (array) config('meta_mcp.allowed_read_only_tools', []);
        if (!in_array($toolName, $allowedTools, true)) {
            throw new RuntimeException(sprintf(
                'Operación bloqueada: la herramienta MCP "%s" no está en la lista blanca de solo lectura.',
                $toolName
            ));
        }

        $serverUrl = trim((string) ($credentials->mcpServerUrl ?? ''));
        if ($serverUrl === '') {
            throw new RuntimeException('La URL del servidor MCP no está configurada.');
        }

        // Validación anti-SSRF obligatoria resolviendo DNS antes de emitir la petición HTTP
        $this->urlValidator->assertSafeUrl($serverUrl);

        $token = trim((string) ($credentials->mcpAuthToken ?? ''));
        $timeout = max(5, (int) config('meta_mcp.timeout_seconds', 30));

        $request = Http::timeout($timeout)->acceptJson();
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id' => uniqid('meta_mcp_', true),
            'method' => 'tools/call',
            'params' => [
                'name' => $toolName,
                'arguments' => $arguments,
            ],
        ];

        $response = $request->post($serverUrl, $payload);

        if ($response->failed()) {
            Log::warning('[MetaMcpClient] Error invocando herramienta MCP.', [
                'tool' => $toolName,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new RuntimeException('Error HTTP comunicándose con el servidor Meta MCP: ' . $response->status());
        }

        $json = $response->json();
        if (isset($json['error'])) {
            $message = (string) ($json['error']['message'] ?? 'Error desconocido en servidor MCP');
            throw new RuntimeException('Error JSON-RPC del servidor Meta MCP: ' . $message);
        }

        return [
            'status' => 'ok',
            'tool' => $toolName,
            'result' => $json['result'] ?? null,
            'message' => 'Consulta MCP de solo lectura completada.',
        ];
    }

    /**
     * Consulta insights en tiempo real mediante el servidor Meta MCP si está habilitado.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function fetchRealtimeInsights(
        MetaIntegrationCredentials|SaasMetaIntegration $integration,
        array $arguments = []
    ): array {
        return $this->callReadOnlyTool($integration, 'get_insights', $arguments);
    }

    /**
     * Ejecuta una prueba de conectividad de solo lectura (ping / tools/list) contra el servidor MCP.
     *
     * @return array{ok: bool, message: string, tools_count: int|null}
     */
    public function ping(MetaIntegrationCredentials|SaasMetaIntegration $integration): array
    {
        $credentials = $integration instanceof SaasMetaIntegration
            ? $integration->toCredentials()
            : $integration;

        $serverUrl = trim((string) ($credentials->mcpServerUrl ?? ''));
        if ($serverUrl === '') {
            return [
                'ok' => false,
                'message' => 'No hay una URL de servidor MCP configurada.',
                'tools_count' => null,
            ];
        }

        // Validación anti-SSRF obligatoria antes de cualquier solicitud HTTP
        $ssrfError = $this->urlValidator->validate($serverUrl);
        if ($ssrfError !== null) {
            return [
                'ok' => false,
                'message' => $ssrfError,
                'tools_count' => null,
            ];
        }

        $token = trim((string) ($credentials->mcpAuthToken ?? ''));
        $timeout = max(5, (int) config('meta_mcp.timeout_seconds', 30));

        $request = Http::timeout($timeout)->acceptJson();
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        $response = $request->post($serverUrl, [
            'jsonrpc' => '2.0',
            'id' => uniqid('meta_mcp_ping_', true),
            'method' => 'tools/list',
            'params' => [],
        ]);

        if ($response->failed()) {
            return [
                'ok' => false,
                'message' => 'El servidor MCP respondió con HTTP ' . $response->status() . '.',
                'tools_count' => null,
            ];
        }

        $json = $response->json();
        if (isset($json['error'])) {
            $errorMsg = (string) ($json['error']['message'] ?? 'Error JSON-RPC en servidor MCP');

            return [
                'ok' => false,
                'message' => $errorMsg,
                'tools_count' => null,
            ];
        }

        $tools = is_array($json['result']['tools'] ?? null) ? $json['result']['tools'] : null;

        return [
            'ok' => true,
            'message' => 'Conexión con servidor Meta MCP verificada correctamente.',
            'tools_count' => $tools !== null ? count($tools) : null,
        ];
    }

    /**
     * Indica el estado básico de configuración del puente MCP sin exponer secretos.
     *
     * @return array<string, mixed>
     */
    public function getStatus(?SaasMetaIntegration $integration = null): array
    {
        return [
            'enabled' => (bool) ($integration?->mcp_enabled ?? false),
            'mode' => 'read_only',
            'has_server_url' => trim((string) ($integration?->mcp_server_url ?? '')) !== '',
            'allowed_tools' => array_values((array) config('meta_mcp.allowed_read_only_tools', [])),
        ];
    }
}
