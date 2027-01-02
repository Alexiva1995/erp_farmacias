<?php

declare(strict_types=1);

namespace App\Services\Growth;

use App\Contracts\Repositories\SaasMetaAdMetricRepositoryInterface;
use App\Data\Growth\MetaIntegrationCredentials;
use App\Models\SaasMetaIntegration;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class MetaAdsSyncService
{
    /**
     * Tipos de acción válidos en Meta Graph API para contabilizar conversaciones iniciadas.
     *
     * @var array<int, string>
     */
    protected const CONVERSATION_ACTION_TYPES = [
        'onsite_conversion.messaging_conversation_started_7d',
        'onsite_conversion.messaging_first_reply',
    ];

    public function __construct(
        protected SaasMetaAdMetricRepositoryInterface $metricRepository
    ) {
    }

    /**
     * Sincroniza métricas diarias de Meta Ads (solo lectura GET) para los últimos N días
     * usando credenciales recibidas por parámetro (desacoplado de .env).
     *
     * @return array{
     *     status: string,
     *     synced_count: int,
     *     pages_fetched: int,
     *     since: string,
     *     until: string,
     *     message: string
     * }
     */
    public function syncLastDays(
        MetaIntegrationCredentials|SaasMetaIntegration $integration,
        ?int $days = null
    ): array {
        $credentials = $integration instanceof SaasMetaIntegration
            ? $integration->toCredentials()
            : $integration;

        $baseUrl = rtrim((string) config('meta_ads.base_url', 'https://graph.facebook.com'), '/');
        $timeout = max(5, (int) config('meta_ads.timeout_seconds', 30));
        $apiVersion = trim($credentials->apiVersion) !== ''
            ? trim($credentials->apiVersion)
            : trim((string) config('meta_ads.api_version', 'v21.0'));

        $safeDays = max(1, min(90, $days ?? (int) config('meta_ads.default_sync_days', 7)));
        $until = Carbon::today()->toDateString();
        $since = Carbon::today()->subDays($safeDays - 1)->toDateString();

        if (!$credentials->metaAdsEnabled) {
            return [
                'status' => 'disabled',
                'synced_count' => 0,
                'pages_fetched' => 0,
                'since' => $since,
                'until' => $until,
                'message' => 'La integración con Meta Ads está deshabilitada en la configuración.',
            ];
        }

        $token = trim((string) ($credentials->accessToken ?? ''));
        $normalizedAccountId = $credentials->normalizedAdAccountId();

        if ($token === '' || $normalizedAccountId === null) {
            throw new RuntimeException('Faltan credenciales de Meta Ads (Ad Account ID o System User Token).');
        }

        $endpoint = sprintf('%s/%s/%s/insights', $baseUrl, $apiVersion, $normalizedAccountId);
        $fields = implode(',', [
            'date_start',
            'campaign_id',
            'campaign_name',
            'adset_id',
            'adset_name',
            'ad_id',
            'ad_name',
            'objective',
            'spend',
            'impressions',
            'reach',
            'clicks',
            'video_play_actions',
            'actions',
        ]);

        $queryParams = [
            'access_token' => $token,
            'level' => 'ad',
            'time_increment' => 1,
            'limit' => 250,
            'fields' => $fields,
            'time_range' => json_encode([
                'since' => $since,
                'until' => $until,
            ]),
        ];

        $syncedCount = 0;
        $pagesFetched = 0;
        $nextUrl = $endpoint;
        $isFirstPage = true;

        // Solo se permiten peticiones GET de solo lectura (ads_read)
        while ($nextUrl !== null && $pagesFetched < 25) {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->get($nextUrl, $isFirstPage ? $queryParams : []);

            $isFirstPage = false;
            $pagesFetched++;

            if ($response->failed()) {
                $errorMessage = (string) ($response->json('error.message') ?? $response->body());
                Log::error('[MetaAdsSync] Error consultando Graph API.', [
                    'status' => $response->status(),
                    'error' => $errorMessage,
                    'since' => $since,
                    'until' => $until,
                ]);
                throw new RuntimeException('Error en Meta Graph API: ' . $errorMessage);
            }

            $payload = $response->json();
            $rows = is_array($payload['data'] ?? null) ? $payload['data'] : [];

            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $date = (string) ($row['date_start'] ?? '');
                $adId = (string) ($row['ad_id'] ?? '');

                if ($date === '' || $adId === '') {
                    continue;
                }

                $attributes = $this->mapInsightRow($row);
                $this->metricRepository->upsertDailyMetric($date, $adId, $attributes);
                $syncedCount++;
            }

            $pagingNext = $payload['paging']['next'] ?? null;
            $nextUrl = is_string($pagingNext) && trim($pagingNext) !== '' ? $pagingNext : null;
        }

        return [
            'status' => 'ok',
            'synced_count' => $syncedCount,
            'pages_fetched' => $pagesFetched,
            'since' => $since,
            'until' => $until,
            'message' => sprintf('Sincronización completada: %d registros procesados (%s al %s).', $syncedCount, $since, $until),
        ];
    }

    /**
     * Prueba la conexión de solo lectura contra Meta Graph API consultando metadatos básicos de la cuenta.
     *
     * @return array{
     *     ok: bool,
     *     account_id: string|null,
     *     account_name: string|null,
     *     currency: string|null,
     *     account_status: int|null,
     *     message: string
     * }
     */
    public function testConnection(MetaIntegrationCredentials|SaasMetaIntegration $integration): array
    {
        $credentials = $integration instanceof SaasMetaIntegration
            ? $integration->toCredentials()
            : $integration;

        $token = trim((string) ($credentials->accessToken ?? ''));
        $normalizedAccountId = $credentials->normalizedAdAccountId();

        if ($token === '' || $normalizedAccountId === null) {
            return [
                'ok' => false,
                'account_id' => $normalizedAccountId,
                'account_name' => null,
                'currency' => null,
                'account_status' => null,
                'message' => 'Faltan credenciales de Meta Ads (Ad Account ID o System User Token).',
            ];
        }

        $baseUrl = rtrim((string) config('meta_ads.base_url', 'https://graph.facebook.com'), '/');
        $timeout = max(5, (int) config('meta_ads.timeout_seconds', 30));
        $apiVersion = trim($credentials->apiVersion) !== ''
            ? trim($credentials->apiVersion)
            : trim((string) config('meta_ads.api_version', 'v21.0'));

        $endpoint = sprintf('%s/%s/%s', $baseUrl, $apiVersion, $normalizedAccountId);

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->get($endpoint, [
                'fields' => 'id,name,currency,account_status',
                'access_token' => $token,
            ]);

        if ($response->failed()) {
            $errorMessage = (string) ($response->json('error.message') ?? $response->body());

            return [
                'ok' => false,
                'account_id' => $normalizedAccountId,
                'account_name' => null,
                'currency' => null,
                'account_status' => null,
                'message' => 'Error en Meta Graph API: ' . $errorMessage,
            ];
        }

        $json = $response->json();

        return [
            'ok' => true,
            'account_id' => isset($json['id']) ? (string) $json['id'] : $normalizedAccountId,
            'account_name' => isset($json['name']) ? (string) $json['name'] : null,
            'currency' => isset($json['currency']) ? (string) $json['currency'] : null,
            'account_status' => isset($json['account_status']) ? (int) $json['account_status'] : null,
            'message' => 'Conexión de solo lectura con Meta Graph API verificada correctamente.',
        ];
    }

    /**
     * Transforma una fila cruda de /insights en el esquema persistible de saas_meta_ad_metrics.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function mapInsightRow(array $row): array
    {
        $spendUsd = round((float) ($row['spend'] ?? 0), 4);
        $conversations = $this->extractConversationsStarted(is_array($row['actions'] ?? null) ? $row['actions'] : []);
        $videoPlays = $this->extractVideoPlays(
            is_array($row['video_play_actions'] ?? null) ? $row['video_play_actions'] : [],
            is_array($row['actions'] ?? null) ? $row['actions'] : []
        );

        $costPerConversation = $conversations > 0
            ? round($spendUsd / $conversations, 4)
            : 0.0;

        return [
            'campaign_id' => $this->nullableString($row['campaign_id'] ?? null),
            'campaign_name' => $this->nullableString($row['campaign_name'] ?? null),
            'adset_id' => $this->nullableString($row['adset_id'] ?? null),
            'adset_name' => $this->nullableString($row['adset_name'] ?? null),
            'ad_name' => $this->nullableString($row['ad_name'] ?? null),
            'objective' => $this->nullableString($row['objective'] ?? null),
            'spend_usd' => $spendUsd,
            'impressions' => (int) ($row['impressions'] ?? 0),
            'reach' => (int) ($row['reach'] ?? 0),
            'clicks' => (int) ($row['clicks'] ?? 0),
            'video_plays' => $videoPlays,
            'messaging_conversations_started' => $conversations,
            'cost_per_conversation' => $costPerConversation,
            'raw_payload' => $row,
        ];
    }

    /**
     * Extrae conversaciones iniciadas desde el array actions priorizando el evento 7d para evitar doble conteo.
     *
     * @param array<int, mixed> $actions
     */
    public function extractConversationsStarted(array $actions): int
    {
        $countsByType = [];

        foreach ($actions as $action) {
            if (!is_array($action)) {
                continue;
            }

            $type = (string) ($action['action_type'] ?? '');
            if (in_array($type, self::CONVERSATION_ACTION_TYPES, true)) {
                $countsByType[$type] = (int) ($countsByType[$type] ?? 0) + (int) ($action['value'] ?? 0);
            }
        }

        // Priorizar messaging_conversation_started_7d si existe; usar messaging_first_reply como respaldo
        if (array_key_exists('onsite_conversion.messaging_conversation_started_7d', $countsByType)) {
            return $countsByType['onsite_conversion.messaging_conversation_started_7d'];
        }

        return (int) ($countsByType['onsite_conversion.messaging_first_reply'] ?? 0);
    }

    /**
     * Extrae reproducciones de video desde video_play_actions o el evento video_view en actions.
     *
     * @param array<int, mixed> $videoPlayActions
     * @param array<int, mixed> $actions
     */
    protected function extractVideoPlays(array $videoPlayActions, array $actions): int
    {
        $total = 0;
        foreach ($videoPlayActions as $item) {
            if (is_array($item)) {
                $total += (int) ($item['value'] ?? 0);
            }
        }

        if ($total > 0) {
            return $total;
        }

        foreach ($actions as $action) {
            if (is_array($action) && (string) ($action['action_type'] ?? '') === 'video_view') {
                $total += (int) ($action['value'] ?? 0);
            }
        }

        return $total;
    }

    /**
     * Normaliza cadenas opcionales evitando almacenar strings vacíos.
     */
    protected function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
