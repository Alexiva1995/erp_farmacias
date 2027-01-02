<?php

declare(strict_types=1);

namespace Tests\Feature\Growth;

use App\Enums\RoleEnum;
use App\Enums\SaasLeadStatusEnum;
use App\Http\Resources\Central\SaasMetaIntegrationResource;
use App\Models\SaasLead;
use App\Models\SaasMetaAdMetric;
use App\Models\SaasMetaIntegration;
use App\Models\User;
use App\Services\Growth\GrowthMetricsService;
use App\Services\Growth\McpUrlValidator;
use App\Services\Growth\MetaAdsSyncService;
use App\Services\Growth\MetaMcpClientService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class MetaAdsSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('meta_ads.api_version', 'v21.0');
        Config::set('meta_ads.base_url', 'https://graph.facebook.com');
        Config::set('meta_ads.lead_source_key', 'meta_ads');
    }

    /**
     * Crea y autentica un usuario administrador central para probar endpoints protegidos de saas_admin.
     */
    protected function actingAsCentralAdmin(): User
    {
        $user = User::query()->create([
            'username' => 'saas_admin_test',
            'email' => 'saas-admin-test@tovaerp.com',
            'password_hash' => bcrypt('secret12345'),
            'role_id' => RoleEnum::ADMIN->value,
            'is_active' => true,
        ]);

        Sanctum::actingAs($user);

        return $user;
    }

    public function test_it_encrypts_tokens_at_rest_and_masks_them_in_api_resource(): void
    {
        $this->actingAsCentralAdmin();

        $plainMetaToken = 'EAAB_SUPER_SECRET_META_TOKEN_9999';
        $plainMcpToken = 'MCP_BEARER_SECRET_TOKEN_4321';

        $integration = SaasMetaIntegration::query()->create([
            'owner_scope' => 'central',
            'tenant_id' => null,
            'name' => 'Cuenta Tova ERP',
            'meta_ads_enabled' => true,
            'ad_account_id' => 'act_123456789012',
            'access_token' => $plainMetaToken,
            'api_version' => 'v21.0',
            'mcp_enabled' => false,
            'mcp_server_url' => null,
            'mcp_auth_token' => $plainMcpToken,
        ]);

        // Verificar encriptación real en reposo (valor raw en BD distinto al texto plano)
        $rawRow = DB::table('saas_meta_integrations')->where('id', $integration->id)->first();
        $this->assertNotNull($rawRow);
        $this->assertNotSame($plainMetaToken, $rawRow->access_token);
        $this->assertNotSame($plainMcpToken, $rawRow->mcp_auth_token);
        $this->assertStringNotContainsString($plainMetaToken, (string) $rawRow->access_token);
        $this->assertStringNotContainsString($plainMcpToken, (string) $rawRow->mcp_auth_token);

        // Verificar desencriptación transparente en el modelo
        $fresh = $integration->fresh();
        $this->assertSame($plainMetaToken, $fresh->access_token);
        $this->assertSame($plainMcpToken, $fresh->mcp_auth_token);

        // Verificar enmascaramiento en Resource
        $resourcePayload = (new SaasMetaIntegrationResource($fresh))->resolve();
        $this->assertTrue($resourcePayload['has_access_token']);
        $this->assertSame('9999', $resourcePayload['access_token_last4']);
        $this->assertTrue($resourcePayload['has_mcp_auth_token']);
        $this->assertSame('4321', $resourcePayload['mcp_auth_token_last4']);
        $this->assertArrayNotHasKey('access_token', $resourcePayload);
        $this->assertArrayNotHasKey('mcp_auth_token', $resourcePayload);

        // Verificar endpoint GET nunca expone secretos en claro
        $response = $this->getJson('/api/central/saas/growth/meta-integration');
        $response->assertOk()
            ->assertJsonPath('data.has_access_token', true)
            ->assertJsonPath('data.access_token_last4', '9999')
            ->assertJsonPath('data.has_mcp_auth_token', true)
            ->assertJsonPath('data.mcp_auth_token_last4', '4321');

        $this->assertStringNotContainsString($plainMetaToken, $response->getContent());
        $this->assertStringNotContainsString($plainMcpToken, $response->getContent());
    }

    public function test_update_preserves_existing_tokens_when_omitted_and_clears_when_requested(): void
    {
        $this->actingAsCentralAdmin();

        $originalMetaToken = 'EAAB_ORIGINAL_TOKEN_7777';
        $originalMcpToken = 'MCP_ORIGINAL_TOKEN_8888';

        $integration = SaasMetaIntegration::query()->create([
            'owner_scope' => 'central',
            'tenant_id' => null,
            'name' => 'Cuenta Tova ERP',
            'meta_ads_enabled' => true,
            'ad_account_id' => 'act_123456789012',
            'access_token' => $originalMetaToken,
            'api_version' => 'v21.0',
            'mcp_enabled' => false,
            'mcp_auth_token' => $originalMcpToken,
        ]);

        // Actualizar sin enviar tokens: debe conservar los existentes
        $response = $this->putJson('/api/central/saas/growth/meta-integration', [
            'name' => 'Cuenta Tova Principal',
            'meta_ads_enabled' => true,
            'ad_account_id' => '987654321000',
            'api_version' => 'v21.0',
            'access_token' => '',
            'mcp_enabled' => false,
            'mcp_server_url' => null,
            'mcp_auth_token' => null,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Cuenta Tova Principal')
            ->assertJsonPath('data.ad_account_id', 'act_987654321000')
            ->assertJsonPath('data.has_access_token', true)
            ->assertJsonPath('data.access_token_last4', '7777')
            ->assertJsonPath('data.has_mcp_auth_token', true)
            ->assertJsonPath('data.mcp_auth_token_last4', '8888');

        $integration->refresh();
        $this->assertSame($originalMetaToken, $integration->access_token);
        $this->assertSame($originalMcpToken, $integration->mcp_auth_token);

        // Limpiar tokens explícitamente mediante flags booleanos
        $clearResponse = $this->putJson('/api/central/saas/growth/meta-integration', [
            'name' => 'Cuenta Tova Principal',
            'meta_ads_enabled' => false,
            'ad_account_id' => 'act_987654321000',
            'api_version' => 'v21.0',
            'clear_access_token' => true,
            'mcp_enabled' => false,
            'clear_mcp_auth_token' => true,
        ]);

        $clearResponse->assertOk()
            ->assertJsonPath('data.has_access_token', false)
            ->assertJsonPath('data.access_token_last4', null)
            ->assertJsonPath('data.has_mcp_auth_token', false)
            ->assertJsonPath('data.mcp_auth_token_last4', null);

        $integration->refresh();
        $this->assertNull($integration->access_token);
        $this->assertNull($integration->mcp_auth_token);
    }

    public function test_ssrf_protection_blocks_private_loopback_and_non_https_mcp_urls(): void
    {
        $this->actingAsCentralAdmin();

        $blockedUrls = [
            'http://localhost:8090/mcp',
            'https://localhost/mcp',
            'http://127.0.0.1:8090/mcp',
            'https://127.0.0.5/mcp',
            'https://10.0.0.5/mcp',
            'https://172.16.0.10/mcp',
            'https://192.168.1.25/mcp',
            'https://169.254.169.254/latest/meta-data/',
            'http://8.8.8.8/mcp', // HTTP bloqueado fuera de entorno local
            'file:///etc/passwd',
        ];

        foreach ($blockedUrls as $url) {
            $response = $this->putJson('/api/central/saas/growth/meta-integration', [
                'meta_ads_enabled' => false,
                'mcp_enabled' => true,
                'mcp_server_url' => $url,
            ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['mcp_server_url']);
        }

        // Verificar que un dominio cuyo DNS resuelve a una IP privada también es bloqueado
        $validatorWithPrivateDns = new McpUrlValidator(static fn (string $host): array => ['10.20.30.40']);
        $this->assertNotNull($validatorWithPrivateDns->validate('https://mcp.internal-alias.example/rpc'));

        // Verificar que un dominio HTTPS que resuelve a una IP pública pasa la validación
        $validatorWithPublicDns = new McpUrlValidator(static fn (string $host): array => ['93.184.216.34']);
        $this->assertNull($validatorWithPublicDns->validate('https://mcp.example.com/rpc'));
    }

    public function test_it_parses_actions_conversations_and_is_idempotent_on_sync_from_database(): void
    {
        $today = now()->toDateString();

        $integration = SaasMetaIntegration::query()->create([
            'owner_scope' => 'central',
            'tenant_id' => null,
            'name' => 'Cuenta Tova ERP',
            'meta_ads_enabled' => true,
            'ad_account_id' => 'act_123456789012',
            'access_token' => 'db-encrypted-system-user-token',
            'api_version' => 'v21.0',
            'mcp_enabled' => false,
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_123456789012/insights*' => Http::sequence()
                ->push([
                    'data' => [
                        [
                            'date_start' => $today,
                            'campaign_id' => 'cmp_1',
                            'campaign_name' => 'Tova Farmacias Video',
                            'adset_id' => 'ads_1',
                            'adset_name' => 'Dueños VE',
                            'ad_id' => 'ad_video_1',
                            'ad_name' => 'Video Demo Inventario',
                            'objective' => 'OUTCOME_ENGAGEMENT',
                            'spend' => '40.00',
                            'impressions' => '5000',
                            'reach' => '4100',
                            'clicks' => '180',
                            'video_play_actions' => [
                                ['action_type' => 'video_view', 'value' => '1200'],
                            ],
                            'actions' => [
                                // Ambos presentes: debe priorizar 7d sin doble conteo
                                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '10'],
                                ['action_type' => 'onsite_conversion.messaging_first_reply', 'value' => '8'],
                            ],
                        ],
                        [
                            'date_start' => $today,
                            'campaign_id' => 'cmp_1',
                            'campaign_name' => 'Tova Farmacias Video',
                            'adset_id' => 'ads_1',
                            'adset_name' => 'Dueños VE',
                            'ad_id' => 'ad_video_2',
                            'ad_name' => 'Video Demo Caja',
                            'objective' => 'OUTCOME_ENGAGEMENT',
                            'spend' => '30.00',
                            'impressions' => '3200',
                            'reach' => '2900',
                            'clicks' => '95',
                            'actions' => [
                                // Solo messaging_first_reply presente: debe usarlo como respaldo
                                ['action_type' => 'onsite_conversion.messaging_first_reply', 'value' => '5'],
                                ['action_type' => 'video_view', 'value' => '640'],
                            ],
                        ],
                    ],
                ], 200)
                ->push([
                    'data' => [
                        [
                            // Misma fecha y ad_id con gasto actualizado -> updateOrCreate sin duplicar
                            'date_start' => $today,
                            'campaign_id' => 'cmp_1',
                            'campaign_name' => 'Tova Farmacias Video',
                            'adset_id' => 'ads_1',
                            'adset_name' => 'Dueños VE',
                            'ad_id' => 'ad_video_1',
                            'ad_name' => 'Video Demo Inventario',
                            'objective' => 'OUTCOME_ENGAGEMENT',
                            'spend' => '50.00',
                            'impressions' => '6000',
                            'reach' => '4800',
                            'clicks' => '210',
                            'actions' => [
                                ['action_type' => 'onsite_conversion.messaging_conversation_started_7d', 'value' => '10'],
                            ],
                        ],
                    ],
                ], 200),
        ]);

        /** @var MetaAdsSyncService $syncService */
        $syncService = app(MetaAdsSyncService::class);

        $firstRun = $syncService->syncLastDays($integration, 1);
        $this->assertSame('ok', $firstRun['status']);
        $this->assertSame(2, $firstRun['synced_count']);
        $this->assertDatabaseCount('saas_meta_ad_metrics', 2);

        $adOne = SaasMetaAdMetric::query()->where('ad_id', 'ad_video_1')->firstOrFail();
        $this->assertSame(10, $adOne->messaging_conversations_started);
        $this->assertEquals(4.0, (float) $adOne->cost_per_conversation);
        $this->assertSame(1200, $adOne->video_plays);

        $adTwo = SaasMetaAdMetric::query()->where('ad_id', 'ad_video_2')->firstOrFail();
        $this->assertSame(5, $adTwo->messaging_conversations_started);
        $this->assertEquals(6.0, (float) $adTwo->cost_per_conversation);
        $this->assertSame(640, $adTwo->video_plays);

        // Segunda corrida vía comando Artisan leyendo desde BD: idempotente y actualiza estado de sync
        $this->artisan('growth:sync-meta-ads', ['--days' => 1])
            ->assertExitCode(0);

        $this->assertDatabaseCount('saas_meta_ad_metrics', 2);

        $adOne->refresh();
        $this->assertEquals(50.0, (float) $adOne->spend_usd);
        $this->assertEquals(5.0, (float) $adOne->cost_per_conversation);

        $integration->refresh();
        $this->assertSame('ok', $integration->last_sync_status);
        $this->assertNull($integration->last_sync_error);
        $this->assertNotNull($integration->last_synced_at);
    }

    public function test_connection_endpoint_verifies_meta_account_read_only(): void
    {
        $this->actingAsCentralAdmin();

        SaasMetaIntegration::query()->create([
            'owner_scope' => 'central',
            'tenant_id' => null,
            'name' => 'Cuenta Tova ERP',
            'meta_ads_enabled' => true,
            'ad_account_id' => 'act_123456789012',
            'access_token' => 'db-token-for-test',
            'api_version' => 'v21.0',
            'mcp_enabled' => false,
        ]);

        Http::fake([
            'https://graph.facebook.com/v21.0/act_123456789012*' => Http::response([
                'id' => 'act_123456789012',
                'name' => 'Tova ERP Venezuela Ads',
                'currency' => 'USD',
                'account_status' => 1,
            ], 200),
        ]);

        $response = $this->postJson('/api/central/saas/growth/meta-integration/test');
        $response->assertOk()
            ->assertJsonPath('data.ok', true)
            ->assertJsonPath('data.meta_ads.ok', true)
            ->assertJsonPath('data.meta_ads.account_name', 'Tova ERP Venezuela Ads')
            ->assertJsonPath('data.meta_ads.currency', 'USD');
    }

    public function test_it_calculates_real_cpl_and_cac_from_paid_meta_ads_leads(): void
    {
        $today = now()->toDateString();

        SaasMetaAdMetric::query()->create([
            'date' => $today,
            'campaign_id' => 'cmp_1',
            'campaign_name' => 'Campaña Meta',
            'ad_id' => 'ad_1',
            'ad_name' => 'Video Ganador',
            'spend_usd' => 150.00,
            'impressions' => 12000,
            'reach' => 9800,
            'clicks' => 300,
            'video_plays' => 4500,
            'messaging_conversations_started' => 30,
            'cost_per_conversation' => 5.00,
        ]);

        // 2 farmacias pagadas con source=meta_ads
        SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Alfa',
            'source' => 'meta_ads',
            'status' => SaasLeadStatusEnum::CLIENTE->value,
        ]);
        SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Beta',
            'source' => 'meta_ads',
            'status' => SaasLeadStatusEnum::CLIENTE->value,
        ]);
        // 1 prospecto aún no pagado con source=meta_ads (no debe dividir el CAC)
        SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Gamma',
            'source' => 'meta_ads',
            'status' => SaasLeadStatusEnum::CONTACTADO->value,
        ]);
        // 1 farmacia pagada de otro canal (no debe mezclarse con CAC Meta Ads)
        SaasLead::query()->create([
            'pharmacy_name' => 'Farmacia Referida',
            'source' => 'manual',
            'status' => SaasLeadStatusEnum::CLIENTE->value,
        ]);

        /** @var GrowthMetricsService $service */
        $service = app(GrowthMetricsService::class);
        $result = $service->getDashboardData($today, $today, 10);

        $this->assertEquals(150.0, $result['summary']['spend_usd']);
        $this->assertSame(30, $result['summary']['messaging_conversations_started']);
        $this->assertEquals(5.0, $result['summary']['cpl_usd']);
        $this->assertSame(3, $result['summary']['leads_meta_ads_count']);
        $this->assertSame(2, $result['summary']['paid_pharmacies_count']);
        $this->assertEquals(75.0, $result['summary']['cac_usd']);
    }

    public function test_mcp_client_blocks_non_read_only_tools_and_ssrf_urls(): void
    {
        $integration = SaasMetaIntegration::query()->create([
            'owner_scope' => 'central',
            'tenant_id' => null,
            'name' => 'Cuenta Tova ERP',
            'meta_ads_enabled' => false,
            'mcp_enabled' => true,
            'mcp_server_url' => 'http://127.0.0.1:8090/mcp',
        ]);

        /** @var MetaMcpClientService $mcpClient */
        $mcpClient = app(MetaMcpClientService::class);

        try {
            $mcpClient->callReadOnlyTool($integration, 'update_campaign_budget', ['campaign_id' => '123', 'daily_budget' => 999]);
            $this->fail('Se esperaba RuntimeException al invocar herramienta MCP de escritura.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('lista blanca', $e->getMessage());
        }

        // Aunque la herramienta esté permitida, debe bloquear la URL SSRF antes de emitir HTTP
        $this->expectException(InvalidArgumentException::class);
        $mcpClient->callReadOnlyTool($integration, 'get_insights', []);
    }
}
