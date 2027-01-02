<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SaasSubscriptionStatusEnum;
use App\Models\SaasLead;
use App\Models\SaasSeller;
use App\Models\SaasSellerRouteLog;
use App\Models\SaasSellerRouteVisit;
use App\Models\SaasSubscription;
use App\Models\SaasSubscriptionPayment;
use App\Services\Tenancy\SaasProspectProtectionService;
use App\Services\Tenancy\SaasRollingForecastService;
use App\Services\Tenancy\SalesRepSettlementService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SaasGrowthControlTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Verifica la protección comercial automática de 60 días y el bloqueo de duplicados.
     */
    public function test_prospect_protection_blocks_duplicates_within_60_days(): void
    {
        $seller = SaasSeller::create([
            'code' => 'REP-01',
            'name' => 'Ana Vendedora',
            'is_active' => true,
        ]);

        $protectionService = app(SaasProspectProtectionService::class);
        $protectedUntil = $protectionService->calculateProtectedUntil(Carbon::today());

        SaasLead::create([
            'pharmacy_name' => 'Farmacia Central C.A.',
            'whatsapp' => '+584121234567',
            'phone_normalized' => $protectionService->normalizePhone('+584121234567'),
            'seller_id' => $seller->id,
            'protected_until' => $protectedUntil,
            'status' => 'contactado',
        ]);

        // Coincidencia por WhatsApp con distinto formato
        $byPhone = $protectionService->checkActiveProtection('Otra Farmacia', '0412-123-4567');
        $this->assertTrue($byPhone['blocked']);
        $this->assertSame($seller->id, $byPhone['lead']['seller_id']);

        // Coincidencia por nombre normalizado
        $byName = $protectionService->checkActiveProtection('  farmacia   central c.a. ', null);
        $this->assertTrue($byName['blocked']);

        // Sin coincidencia
        $clean = $protectionService->checkActiveProtection('Farmacia Nueva', '04149998877');
        $this->assertFalse($clean['blocked']);
    }

    /**
     * Verifica la regla automática de día validado (>= 5 visitas con nombre, hora y foto).
     */
    public function test_route_day_requires_at_least_five_visits_with_full_evidence(): void
    {
        $seller = SaasSeller::create([
            'code' => 'REP-02',
            'name' => 'Carla Ruta',
            'is_active' => true,
        ]);

        $routeLog = SaasSellerRouteLog::create([
            'seller_id' => $seller->id,
            'route_date' => '2026-12-10',
            'visits_count' => 5,
            'status' => 'pending',
        ]);

        // 4 visitas completas + 1 sin foto -> NO válido
        for ($i = 1; $i <= 4; $i++) {
            SaasSellerRouteVisit::create([
                'route_log_id' => $routeLog->id,
                'pharmacy_name' => "Farmacia {$i}",
                'visited_at' => '10:00',
                'photo_path' => "routes/photo_{$i}.jpg",
            ]);
        }
        $missingPhoto = SaasSellerRouteVisit::create([
            'route_log_id' => $routeLog->id,
            'pharmacy_name' => 'Farmacia 5',
            'visited_at' => '11:00',
            'photo_path' => null,
        ]);

        $service = app(SalesRepSettlementService::class);
        $evalInvalid = $service->evaluateRouteDay($routeLog->fresh(), 5);
        $this->assertFalse($evalInvalid['is_valid']);
        $this->assertSame(4, $evalInvalid['qualified_visits_count']);
        $this->assertSame(1, $evalInvalid['missing_evidence_count']);

        // Completar foto de la 5ta visita -> SÍ válido
        $missingPhoto->update(['photo_path' => 'routes/photo_5.jpg']);
        $evalValid = $service->evaluateRouteDay($routeLog->fresh(), 5);
        $this->assertTrue($evalValid['is_valid']);
        $this->assertSame(5, $evalValid['qualified_visits_count']);
    }

    /**
     * Verifica cálculo de liquidación: cierres 100%, recurrente 15%, suspensión por mora
     * y escalamiento a 20% + bonos al cruzar 30 farmacias activas.
     */
    public function test_settlement_calculates_closing_recurring_mora_and_bonus_ladder(): void
    {
        $seller = SaasSeller::create([
            'code' => 'REP-03',
            'name' => 'Lucía Top',
            'is_active' => true,
        ]);

        // 1 cierre del mes (solo 1er pago) -> comisión cierre 100% ($30)
        $closingSub = SaasSubscription::create([
            'company_name' => 'Farmacia Cierre',
            'plan_code' => 'basic',
            'billing_cycle' => 'monthly',
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'price_agreed_usd' => 30,
            'seller_id' => $seller->id,
        ]);
        SaasSubscriptionPayment::create([
            'saas_subscription_id' => $closingSub->id,
            'amount_usd' => 30,
            'status' => 'approved',
            'paid_at' => '2026-12-05 10:00:00',
        ]);

        // 1 farmacia en mora -> comisión suspendida ($0)
        $overdueSub = SaasSubscription::create([
            'company_name' => 'Farmacia Mora',
            'plan_code' => 'basic',
            'billing_cycle' => 'monthly',
            'status' => SaasSubscriptionStatusEnum::PAST_DUE->value,
            'price_agreed_usd' => 30,
            'seller_id' => $seller->id,
        ]);
        SaasSubscriptionPayment::create([
            'saas_subscription_id' => $overdueSub->id,
            'amount_usd' => 30,
            'status' => 'approved',
            'paid_at' => '2026-10-05 10:00:00',
        ]);
        SaasSubscriptionPayment::create([
            'saas_subscription_id' => $overdueSub->id,
            'amount_usd' => 30,
            'status' => 'approved',
            'paid_at' => '2026-11-05 10:00:00',
        ]);

        // 30 farmacias activas con 2 meses consecutivos pagados -> tasa sube a 20% ($6) y activa hitos 10/20/30
        for ($i = 1; $i <= 30; $i++) {
            $sub = SaasSubscription::create([
                'company_name' => "Farmacia Activa {$i}",
                'plan_code' => 'basic',
                'billing_cycle' => 'monthly',
                'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
                'price_agreed_usd' => 30,
                'seller_id' => $seller->id,
            ]);
            SaasSubscriptionPayment::create([
                'saas_subscription_id' => $sub->id,
                'amount_usd' => 30,
                'status' => 'approved',
                'paid_at' => '2026-11-05 10:00:00',
            ]);
            SaasSubscriptionPayment::create([
                'saas_subscription_id' => $sub->id,
                'amount_usd' => 30,
                'status' => 'approved',
                'paid_at' => '2026-12-05 10:00:00',
            ]);
        }

        $service = app(SalesRepSettlementService::class);
        $report = $service->calculateMonthlySettlement($seller, '2026-12');

        $this->assertSame(30, $report['summary']['active_clients_count']);
        $this->assertSame(20.0, $report['summary']['recurring_rate_pct']);
        $this->assertTrue($report['summary']['recurring_upgraded']);
        $this->assertSame(30.0, $report['summary']['closing_total_usd']);
        $this->assertSame(180.0, $report['summary']['recurring_total_usd']); // 30 * $6
        $this->assertSame(300.0, $report['summary']['milestone_bonus_total_usd']); // $50 + $100 + $150
        $this->assertNotEmpty($report['suspended_clients']);
    }

    /**
     * Verifica el cálculo y congelación de un snapshot mensual real.
     */
    public function test_monthly_snapshot_freezes_real_metrics(): void
    {
        SaasLead::create([
            'pharmacy_name' => 'Farmacia Ads 1',
            'source' => 'meta_ads',
            'channel' => 'meta_ads',
            'status' => 'cliente',
            'first_paid_at' => '2026-12-12',
        ]);

        $sub = SaasSubscription::create([
            'company_name' => 'Farmacia Ads 1',
            'plan_code' => 'basic',
            'billing_cycle' => 'monthly',
            'status' => SaasSubscriptionStatusEnum::ACTIVE->value,
            'price_agreed_usd' => 30,
        ]);

        SaasSubscriptionPayment::create([
            'saas_subscription_id' => $sub->id,
            'amount_usd' => 30,
            'status' => 'approved',
            'paid_at' => '2026-12-12 09:00:00',
        ]);

        $forecastService = app(SaasRollingForecastService::class);
        $snapshot = $forecastService->closeMonthlySnapshot('2026-12', 10.0, 'Cierre diciembre');

        $this->assertTrue($snapshot->is_closed);
        $this->assertSame('2026-12', $snapshot->period);
        $this->assertSame(1, $snapshot->new_from_ads);
        $this->assertSame(30.0, (float) $snapshot->mrr_real_usd);
        $this->assertSame(30.0, (float) $snapshot->collected_real_usd);
        $this->assertSame(20.0, (float) $snapshot->net_cashflow_usd); // 30 - 10 fixed
    }
}
