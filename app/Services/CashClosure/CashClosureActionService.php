<?php

declare(strict_types=1);

namespace App\Services\CashClosure;

use App\Models\CashClosing;
use Illuminate\Support\Facades\Auth;
use Exception;
use Illuminate\Support\Collection;
use App\Http\Requests\CashClosure\CloseCashClosureRequest;
use App\Http\Requests\CashClosure\StoreThirdPartyCollectionRequest;
use App\Models\CashThirdPartyCollection;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Mail;
use App\Mail\ReporteCierreCajaMail;
use App\Mail\ReporteHistoryCierreCajaMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Models\DailyCashClosure;
use App\Services\Resources\ResourceService;
use App\Models\Transaction;
use App\Models\Category;

class CashClosureActionService
{

    protected ResourceService $resourceService;

    public function __construct(ResourceService $resourceService)
    {
        $this->resourceService = $resourceService;
    }


    public function generateClosingTransactions(CashClosing $cashClosure)
    {
        // Idempotencia: Eliminar transacciones previas asociadas a este cierre de caja
        Transaction::where(function ($q) use ($cashClosure) {
            $q->where('description', "Cierre de caja #" . $cashClosure->id)
              ->orWhere('description', "Abono a crédito en Cierre de caja #" . $cashClosure->id)
              ->orWhere('description', 'like', "Recaudación Terceros%Cierre de caja #" . $cashClosure->id);
        })->delete();

        // Determinar fecha real de cierre de la caja (no created_at)
        $transactionDate = $cashClosure->closing_date
            ? Carbon::parse($cashClosure->closing_date)->toDateString()
            : Carbon::now()->toDateString();

        $metrics = [
            'bs_mobile' => ['currency' => 'BS', 'type' => 'MOBILE'],
            'bs_biopago' => ['currency' => 'BS', 'type' => 'BIOPAGO'],
            'bs_transfer' => ['currency' => 'BS', 'type' => 'TRANSFER'],
            'bs_card_debito' => ['currency' => 'BS', 'type' => 'CARD'],
            'bs_card_credit' => ['currency' => 'BS', 'type' => 'CARD'],
            'bs_cash' => ['currency' => 'BS', 'type' => 'CASH'],
            'cop_cash' => ['currency' => 'COP', 'type' => 'CASH'],
            'cop_spare' => ['currency' => 'COP', 'type' => 'CASH'],
            'cop_transfer' => ['currency' => 'COP', 'type' => 'TRANSFER'],
            'usd_cash' => ['currency' => 'USD', 'type' => 'CASH'],
            'usd_credit' => ['currency' => 'USD', 'type' => 'CREDIT'],
            'usd_transfer' => ['currency' => 'USD', 'type' => 'TRANSFER'],
            'usd_binance' => ['currency' => 'USD', 'type' => 'BINANCE'],
            'usd_paypal' => ['currency' => 'USD', 'type' => 'PAYPAL'],

            // Pagos de créditos
            'bs_cash_payment_credit' => ['currency' => 'BS', 'type' => 'CASH'],
            'bs_card_payment_credit' => ['currency' => 'BS', 'type' => 'CARD'],
            'bs_transfer_payment_credit' => ['currency' => 'BS', 'type' => 'TRANSFER'],
            'bs_mobile_payment_credit' => ['currency' => 'BS', 'type' => 'MOBILE'],
            'bs_biopago_payment_credit' => ['currency' => 'BS', 'type' => 'BIOPAGO'],
            'cop_cash_payment_credit' => ['currency' => 'COP', 'type' => 'CASH'],
            'cop_transfer_payment_credit' => ['currency' => 'COP', 'type' => 'TRANSFER'],
            'usd_transfer_payment_credit' => ['currency' => 'USD', 'type' => 'TRANSFER'],
            'usd_cash_payment_credit' => ['currency' => 'USD', 'type' => 'CASH'],
            'usd_paypal_payment_credit' => ['currency' => 'USD', 'type' => 'PAYPAL'],
            'usd_binance_payment_credit' => ['currency' => 'USD', 'type' => 'BINANCE'],
        ];

        // Obtenemos los valores numéricos de las tasas (rate) indexados por el código de moneda
        $rates = DB::table('exchange_rates')->pluck('rate', 'currency_code');
        $bsRate = $rates['BCV'] ?? ($rates['EUR'] ?? ($rates['BS'] ?? 1.0000));
        $copRate = $rates['COP'] ?? 1.0000;

        foreach ($metrics as $field => $info) {
            $amount = (float) $cashClosure->$field;

            if ($amount > 0) {
                $exchangeRateValue = 1.0000; // Valor base para USD

                if ($info['currency'] === 'BS') {
                    $exchangeRateValue = (float) $bsRate;
                } elseif ($info['currency'] === 'COP') {
                    $exchangeRateValue = (float) $copRate;
                } elseif ($info['currency'] !== 'USD') {
                    $exchangeRateValue = (float) ($rates[$info['currency']] ?? 1.0000);
                }

                Transaction::create([
                    'user_id' => $cashClosure->seller_id,
                    'category_id' => null,
                    'description' => "Cierre de caja #" . $cashClosure->id,
                    'currency' => $info['currency'],
                    'type' => $info['type'],
                    'amount' => $amount,
                    'movement_type' => 'IN',
                    'transaction_date' => $transactionDate,
                    'exchange_rate' => $exchangeRateValue,
                ]);

                // Si es un abono o pago de crédito recibido, registrar la disminución en la cuenta de Crédito
                if (str_contains($field, '_payment_credit')) {
                    $creditDeductionUsd = match ($info['currency']) {
                        'USD' => $amount,
                        'COP' => $copRate > 0 ? round($amount / $copRate, 2) : 0,
                        'BS'  => $bsRate > 0  ? round($amount / $bsRate, 2)  : 0,
                        default => $amount
                    };

                    if ($creditDeductionUsd > 0) {
                        Transaction::create([
                            'user_id' => $cashClosure->seller_id,
                            'category_id' => null,
                            'description' => "Abono a crédito en Cierre de caja #" . $cashClosure->id,
                            'currency' => 'USD',
                            'type' => 'CREDIT',
                            'amount' => $creditDeductionUsd,
                            'movement_type' => 'OUT',
                            'transaction_date' => $transactionDate,
                            'exchange_rate' => 1.0000,
                        ]);
                    }
                }
            }
        }

        // Registrar recaudos de terceros (ej. guías Zoom) en un asiento separado de las ventas
        $thirdPartyGroups = $cashClosure->thirdPartyCollections()
            ->select('provider', 'currency', DB::raw('SUM(amount) as total_amount'))
            ->groupBy('provider', 'currency')
            ->get();

        foreach ($thirdPartyGroups as $group) {
            $tpAmount = (float) $group->total_amount;
            if ($tpAmount <= 0) {
                continue;
            }

            $tpRate = match ($group->currency) {
                'BS' => (float) $bsRate,
                'COP' => (float) $copRate,
                default => 1.0000,
            };

            Transaction::create([
                'user_id' => $cashClosure->seller_id,
                'category_id' => null,
                'description' => "Recaudación Terceros ({$group->provider}) - Cierre de caja #" . $cashClosure->id,
                'currency' => $group->currency,
                'type' => 'CASH',
                'amount' => $tpAmount,
                'movement_type' => 'IN',
                'transaction_date' => $transactionDate,
                'exchange_rate' => $tpRate,
            ]);
        }
    }

    public function allCashClosing(): ?CashClosing
    {
        $sellerId = Auth::id();
        $cashClosing = CashClosing::where('seller_id', $sellerId)
            ->where('status', CashClosing::OPEN)
            ->orderByDesc('id')
            ->first();

        if ($cashClosing) {
            $cashClosing->setAttribute('blind_cash_closure', !empty(\App\Models\GeneralSetting::first()?->blind_cash_closure));
        }

        return $cashClosing;
    }
    public function closeCashClosing(CloseCashClosureRequest $request): JsonResponse
    {
        $validatedData = $request->validated();
        $sellerId = Auth::id();
        $cashClosure = CashClosing::findOrFail($validatedData['id']);
        // Si hay órdenes pendientes o reservadas asociadas al cierre, las pasamos a ABANDONED para permitir el cierre
        $pendingOrders = $cashClosure->orders()->whereIn('status', [Order::RESERVED, Order::PENDING])->get();
        if ($pendingOrders->isNotEmpty()) {
            foreach ($pendingOrders as $pendingOrder) {
                $pendingOrder->status = Order::ABANDONED;
                $pendingOrder->save();
            }
        }

        $updateData = [
            'status' => CashClosing::CLOSED,
            'total_cop' => $validatedData['total_cop'],
            'cop_spare' => $validatedData['sobrante_en_peso'],
            'cop_delivered' => $validatedData['entregar_efectivo_cop'],
            'closing_date' => Carbon::now(),
        ];

        if (!empty($validatedData['is_blind'])) {
            $decCop = (float) ($validatedData['declared_cop'] ?? 0);
            $decCopTransfer = (float) ($validatedData['declared_cop_transfer'] ?? 0);
            $decUsd = (float) ($validatedData['declared_usd'] ?? 0);
            $decCredit = (float) ($validatedData['declared_credit'] ?? 0);
            $decBsMobile = (float) ($validatedData['declared_bs_mobile'] ?? 0);
            $decBsCard = (float) ($validatedData['declared_bs_card'] ?? 0);

            // Calcular el efectivo teórico neto real esperado en gaveta (Ventas Cash + Abonos + Recaudos Terceros - Vueltos/Ajustes)
            $sysCop = (float) ($cashClosure->cop_cash + ($cashClosure->cop_cash_payment_credit ?? 0) + ($cashClosure->cop_third_party_cash ?? 0));
            $sysCopTransfer = (float) $cashClosure->cop_transfer;
            $sysUsd = (float) ($cashClosure->usd_cash + ($cashClosure->usd_cash_payment_credit ?? 0) + ($cashClosure->usd_third_party_cash ?? 0));
            $sysCredit = (float) $cashClosure->usd_credit;
            $sysBsMobile = (float) ($cashClosure->bs_transfer + $cashClosure->bs_mobile);
            $sysBsCard = (float) ($cashClosure->bs_card_debito + $cashClosure->bs_card_credit);

            $diffCop = round($decCop - $sysCop, 2);
            $sobrante = max(0.0, $diffCop);
            $updateData['cop_spare'] = $sobrante;
            $updateData['cop_delivered'] = $decCop;
            // total_cop original
            $origTotalCop = (float) $cashClosure->total_cop;
            $updateData['total_cop'] = $origTotalCop + $sobrante;

            $updateData['declared_cop'] = $decCop;
            $updateData['declared_cop_transfer'] = $decCopTransfer;
            $updateData['declared_usd'] = $decUsd;
            $updateData['declared_credit'] = $decCredit;
            $updateData['declared_bs_mobile'] = $decBsMobile;
            $updateData['declared_bs_card'] = $decBsCard;

            $updateData['diff_cop'] = $diffCop;
            $updateData['diff_cop_transfer'] = round($decCopTransfer - $sysCopTransfer, 2);
            $updateData['diff_usd'] = round($decUsd - $sysUsd, 2);
            $updateData['diff_credit'] = round($decCredit - $sysCredit, 2);
            $updateData['diff_bs_mobile'] = round($decBsMobile - $sysBsMobile, 2);
            $updateData['diff_bs_card'] = round($decBsCard - $sysBsCard, 2);

            $mismatches = [];
            $notes = [];

            if (round($decCop, 2) != round($sysCop, 2)) {
                $mismatches[] = 'cop';
                $notes[] = "COP Físico: Declarado " . number_format($decCop, 2) . " / Sistema " . number_format($sysCop, 2);
            }
            if (round($decCopTransfer, 2) != round($sysCopTransfer, 2)) {
                $mismatches[] = 'cop_transfer';
                $notes[] = "Transf. COP (Bancolombia): Declarado " . number_format($decCopTransfer, 2) . " / Sistema " . number_format($sysCopTransfer, 2);
            }
            if (round($decUsd, 2) != round($sysUsd, 2)) {
                $mismatches[] = 'usd';
                $notes[] = "USD: Declarado " . number_format($decUsd, 2) . " / Sistema " . number_format($sysUsd, 2);
            }
            if (round($decCredit, 2) != round($sysCredit, 2)) {
                $mismatches[] = 'credit';
                $notes[] = "Crédito USD: Declarado " . number_format($decCredit, 2) . " / Sistema " . number_format($sysCredit, 2);
            }
            if (round($decBsMobile, 2) != round($sysBsMobile, 2)) {
                $mismatches[] = 'bs_mobile';
                $notes[] = "Transf/PM BS: Declarado " . number_format($decBsMobile, 2) . " / Sistema " . number_format($sysBsMobile, 2);
            }
            if (round($decBsCard, 2) != round($sysBsCard, 2)) {
                $mismatches[] = 'bs_card';
                $notes[] = "Tarjetas BS: Declarado " . number_format($decBsCard, 2) . " / Sistema " . number_format($sysBsCard, 2);
            }

            $updateData['blind_mismatches'] = json_encode($mismatches);
            $updateData['blind_note'] = implode(' | ', $notes);

            // Enviar notificación detallada por Telegram al administrador sobre la declaración del cierre ciego si la notificación está activa
            try {
                $isNotifyActive = \App\Models\TelegramCommand::where('module', 'generales')
                    ->where('command', '/cierre_individual')
                    ->value('is_active') ?? true;

                if ($isNotifyActive) {
                    $telegram = resolve(\App\Services\TelegramService::class);
                    $sellerName = $cashClosure->seller?->username ?? "Cajero #{$cashClosure->seller_id}";
                    $hasMismatch = !empty($mismatches);
                    
                    $msg = $hasMismatch 
                        ? "🚨 *[ALERTA: DESCUADRE EN CIERRE DE CAJA]* 🚨\n\n" 
                        : "✅ *[NOTIFICACIÓN: CIERRE DE CAJA RECIBIDO]* ✅\n\n";
                        
                    $msg .= "👤 *Cajero:* {$sellerName}\n"
                          . "🆔 *Cierre ID:* #{$cashClosure->id}\n"
                          . "📅 *Fecha:* " . now()->format('d/m/Y g:i A') . "\n\n";

                    if ($hasMismatch) {
                        $msg .= "*Descuadres / Diferencias encontradas:*\n";
                        foreach ($notes as $note) {
                            $msg .= "• {$note}\n";
                        }
                    } else {
                        $msg .= "✨ *Estado:* Cierre cuadrado correctamente sin diferencias.\n";
                    }

                    $msg .= "\n📊 *Ventas registradas por el Sistema:*\n"
                          . "• Efectivo COP: " . number_format($sysCop, 2) . " COP\n"
                          . "• Efectivo USD: $" . number_format($sysUsd, 2) . "\n"
                          . "• Pago Móvil / Transf BS: Bs " . number_format($sysBsMobile, 2) . "\n"
                          . "• Tarjetas BS: Bs " . number_format($sysBsCard, 2) . "\n"
                          . "• Crédito USD: $" . number_format($sysCredit, 2) . "\n"
                          . "• Transferencia COP: " . number_format($sysCopTransfer, 2) . " COP\n";

                    $msg .= "\n💵 *Declaración física del cajero:*\n"
                          . "• Efectivo COP: " . number_format($decCop, 2) . " COP\n"
                          . "• Efectivo USD: $" . number_format($decUsd, 2) . "\n"
                          . "• Pago Móvil / Transf BS: Bs " . number_format($decBsMobile, 2) . "\n"
                          . "• Tarjetas BS: Bs " . number_format($decBsCard, 2) . "\n";

                    $telegram->sendToAdmin($msg);
                }
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error('[TelegramNotify] Error al enviar alerta de cierre a Telegram: ' . $e->getMessage());
            }
        }

        $cashClosure->update($updateData);

        $cashClosure->refresh()->load(['orders', 'seller.employee']);

        //pdf cierre
        /*  $htmlContent = mb_convert_encoding($validatedData['ticket_html'], 'UTF-8', 'UTF-8');
          $pdf = PDF::loadHTML($htmlContent);
          $pdfContent = $pdf->output();
          $destinatariosTo = ['cierres@farmaciabs.com'];
          $namePDF = 'Cierre de caja' . $cashClosure->id . '.pdf';*/
        //Mail::to($destinatariosTo)->send(new ReporteCierreCajaMail($pdfContent, $namePDF));

        //pdf history
        /* $historyHtmlContent = mb_convert_encoding($validatedData['history_html'], 'UTF-8', 'UTF-8');
         $pdfHistory = Pdf::loadHTML($historyHtmlContent);
         $pdfHistoryContent = $pdfHistory->output();
         $destinatariosToHistory = ['alexisvalera@farmaciabs.com'];
         $nameHistoryPDF = 'Historial_de_Cierre_' . $cashClosure->id . '.pdf';*/
        //Mail::to($destinatariosToHistory)->send(new ReporteHistoryCierreCajaMail($pdfHistoryContent, $nameHistoryPDF));

        // $this->generateClosingTransactions($cashClosure);




        return response()->json([
            'success' => true,
            'message' => 'Caja cerrada exitosamente.',
            'cash_closure_data' => $cashClosure,
        ], 200);
    }


    public function closeDailyCashClosure(?Carbon $targetDate = null): ?DailyCashClosure
    {
        $date = $targetDate ? $targetDate->copy() : Carbon::today();
        $isPastDate = $date->toDateString() < Carbon::today()->toDateString();

        $cashClosings = CashClosing::whereDate('closing_date', $date->toDateString())
            ->where(function ($q) {
                $q->where('total_sales', '>', 0.0)
                  ->orWhere('usd_delivered', '>', 0.0)
                  ->orWhere('cop_delivered', '>', 0.0)
                  ->orWhere('bs_delivered', '>', 0.0)
                  ->orWhere('usd_cash_payment_credit', '>', 0.0)
                  ->orWhere('usd_transfer_payment_credit', '>', 0.0)
                  ->orWhere('cop_cash_payment_credit', '>', 0.0)
                  ->orWhere('bs_cash_payment_credit', '>', 0.0)
                  ->orWhere('total_usd', '>', 0.0)
                  ->orWhere('total_cop', '>', 0.0)
                  ->orWhere('total_bs', '>', 0.0)
                  ->orWhere('usd_third_party_cash', '>', 0.0)
                  ->orWhere('cop_third_party_cash', '>', 0.0)
                  ->orWhere('bs_third_party_cash', '>', 0.0);
            })
            ->whereNull('daily_closure_id')
            ->get();

        if ($cashClosings->isEmpty()) {
            return null;
        }

        DB::beginTransaction();
        try {
            $targetTimestamp = $isPastDate
                ? Carbon::parse($date->toDateString() . ' 23:59:59')
                : Carbon::now();

            // Si ya existe un cierre diario para esa fecha, asociar las cajas pendientes y recalcular
            $existingDaily = DailyCashClosure::whereDate('created_at', $date->toDateString())
                ->orderByDesc('id')
                ->first();

            if ($existingDaily) {
                foreach ($cashClosings as $cashClosing) {
                    $cashClosing->update([
                        'status' => CashClosing::CLOSED,
                        'daily_closure_id' => $existingDaily->id,
                        'closing_date' => $cashClosing->closing_date ?? $targetTimestamp,
                    ]);

                    $this->generateClosingTransactions($cashClosing);
                }

                $this->recalculateDailyClosureTotals($existingDaily);
                DB::commit();
                return $existingDaily->fresh();
            }

            $dailyCashClosureInstance = new \App\Models\DailyCashClosure();
            $TotalCopPaymentInUsd = $dailyCashClosureInstance->getTotalCopPaymentInUsd($cashClosings);
            $TotalBsPaymentInUsd = $dailyCashClosureInstance->getTotalBsPaymentInUsd($cashClosings);
            $TotalCopDeliveryInUsd = $dailyCashClosureInstance->getTotalCopDeliveryInUsd($cashClosings);
            $TotalBsDeliveryInUsd = $dailyCashClosureInstance->getTotalBsDeliveryInUsd($cashClosings);

            $dailyClosureBsSum = (float) $cashClosings->sum('bs_cash')
                + (float) $cashClosings->sum('bs_card_debito')
                + (float) $cashClosings->sum('bs_card_credit')
                + (float) $cashClosings->sum('bs_transfer')
                + (float) $cashClosings->sum('bs_mobile')
                + (float) $cashClosings->sum('bs_biopago');

            $dailyClosure = new DailyCashClosure([
                'total_sales'          => $cashClosings->sum('total_sales'),
                'total_usd'            => $cashClosings->sum('total_usd'),
                'total_cop'            => $cashClosings->sum('total_cop'),
                'total_bs'             => $dailyClosureBsSum > 0 ? $dailyClosureBsSum : $cashClosings->sum('total_bs'),
                // Suma colapsada (compatibilidad)
                'bs_card'              => $cashClosings->sum('bs_card_debito') + $cashClosings->sum('bs_card_credit'),
                // Desglose Bs por método
                'bs_cash'              => $cashClosings->sum('bs_cash'),
                'bs_card_debito'       => $cashClosings->sum('bs_card_debito'),
                'bs_card_credit'       => $cashClosings->sum('bs_card_credit'),
                'bs_transfer'          => $cashClosings->sum('bs_transfer'),
                'bs_mobile'            => $cashClosings->sum('bs_mobile'),
                'bs_biopago'           => $cashClosings->sum('bs_biopago'),
                // Desglose USD por método
                'usd_cash'             => $cashClosings->sum('usd_cash'),
                'usd_transfer'         => $cashClosings->sum('usd_transfer'),
                'usd_paypal'           => $cashClosings->sum('usd_paypal'),
                'usd_binance'          => $cashClosings->sum('usd_binance'),
                // Desglose COP por método
                'cop_cash'             => $cashClosings->sum('cop_cash'),
                'cop_transfer'         => $cashClosings->sum('cop_transfer'),
                'cop_spare'            => $cashClosings->sum('cop_spare'),
                // Totales consolidados
                'usd_delivered'        => $cashClosings->sum('usd_delivered'),
                'usd_third_party_cash' => $cashClosings->sum('usd_third_party_cash'),
                'cop_delivered'        => $cashClosings->sum('cop_delivered'),
                'cop_third_party_cash' => $cashClosings->sum('cop_third_party_cash'),
                'bs_delivered'         => $cashClosings->sum('bs_delivered'),
                'bs_third_party_cash'  => $cashClosings->sum('bs_third_party_cash'),
                'total_credits'        => $cashClosings->sum('usd_credit'),
                'total_payment_credit' => $cashClosings->sum('usd_transfer_payment_credit') + $cashClosings->sum('usd_cash_payment_credit') + $cashClosings->sum('usd_paypal_payment_credit') + $cashClosings->sum('usd_binance_payment_credit') + $TotalCopPaymentInUsd + $TotalBsPaymentInUsd,
                'total_delivery'       => $TotalCopDeliveryInUsd + $cashClosings->sum('usd_delivered') + $cashClosings->sum('usd_transfer') + $cashClosings->sum('usd_paypal') + $cashClosings->sum('usd_binance') + $TotalBsDeliveryInUsd,
            ]);

            if ($isPastDate) {
                $dailyClosure->timestamps = false;
                $dailyClosure->created_at = $targetTimestamp;
                $dailyClosure->updated_at = $targetTimestamp;
            }
            $dailyClosure->save();

            foreach ($cashClosings as $cashClosing) {
                $cashClosing->update([
                    'status' => CashClosing::CLOSED,
                    'daily_closure_id' => $dailyClosure->id,
                    'closing_date' => $cashClosing->closing_date ?? $targetTimestamp,
                ]);

                $this->generateClosingTransactions($cashClosing);
            }

            DB::commit();
            return $dailyClosure;
        } catch (\Exception $e) {
            DB::rollBack();
            throw new \Exception('Error al realizar el cierre de caja diario consolidado: ' . $e->getMessage());
        }
    }

    /**
     * Consolida todas las fechas pendientes (días anteriores y opcionalmente hoy) con cajas sin cierre diario.
     */
    public function closePendingDailyClosures(bool $includeToday = true, bool $dryRun = false): array
    {
        // Completar closing_date faltante usando la última orden completada o created_at del cierre
        if (!$dryRun) {
            $missingDateClosings = CashClosing::whereNull('daily_closure_id')
                ->whereNull('closing_date')
                ->where(function ($q) {
                    $q->where('total_sales', '>', 0.0)
                      ->orWhere('total_usd', '>', 0.0)
                      ->orWhere('total_cop', '>', 0.0)
                      ->orWhere('total_bs', '>', 0.0);
                })
                ->get();

            foreach ($missingDateClosings as $box) {
                $latestOrder = $box->orders()->where('status', Order::COMPLETED)->orderByDesc('created_at')->first();
                $box->closing_date = $latestOrder?->created_at ?? $box->created_at ?? Carbon::now();
                $box->save();
            }
        }

        $query = CashClosing::whereNull('daily_closure_id')
            ->whereNotNull('closing_date')
            ->where(function ($q) {
                $q->where('total_sales', '>', 0.0)
                  ->orWhere('usd_delivered', '>', 0.0)
                  ->orWhere('cop_delivered', '>', 0.0)
                  ->orWhere('bs_delivered', '>', 0.0)
                  ->orWhere('usd_cash_payment_credit', '>', 0.0)
                  ->orWhere('usd_transfer_payment_credit', '>', 0.0)
                  ->orWhere('cop_cash_payment_credit', '>', 0.0)
                  ->orWhere('bs_cash_payment_credit', '>', 0.0)
                  ->orWhere('total_usd', '>', 0.0)
                  ->orWhere('total_cop', '>', 0.0)
                  ->orWhere('total_bs', '>', 0.0)
                  ->orWhere('usd_third_party_cash', '>', 0.0)
                  ->orWhere('cop_third_party_cash', '>', 0.0)
                  ->orWhere('bs_third_party_cash', '>', 0.0);
            });

        if (!$includeToday) {
            $query->whereDate('closing_date', '<', Carbon::today()->toDateString());
        }

        $dates = $query->select(DB::raw('DATE(closing_date) as closing_day'))
            ->groupBy('closing_day')
            ->orderBy('closing_day', 'asc')
            ->pluck('closing_day')
            ->all();

        $processedDates = [];

        if (!$dryRun) {
            foreach ($dates as $day) {
                $daily = $this->closeDailyCashClosure(Carbon::parse($day));
                if ($daily) {
                    $processedDates[] = [
                        'date' => $day,
                        'daily_closure_id' => $daily->id,
                    ];
                }
            }
        }

        return [
            'pending_dates' => $dates,
            'processed_count' => $dryRun ? count($dates) : count($processedDates),
            'processed' => $processedDates,
        ];
    }

    public function getMonthlySalesSummaryData(): array
    {

        $currentMonthStart = Carbon::now()->startOfMonth();
        $currentMonthEnd = Carbon::now();
        $lastMonthStart = Carbon::now()->subMonthNoOverflow()->startOfMonth();
        $lastMonthEnd = Carbon::now()->subMonthNoOverflow()->endOfMonth();

        $currentDays = $currentMonthStart->diffInDays($currentMonthEnd) + 1;
        $currentDays = ($currentDays === 0) ? 1 : $currentDays;

        $currentMonthTotal = CashClosing::where('status', CashClosing::CLOSED)
            ->whereBetween('closing_date', [$currentMonthStart, $currentMonthEnd])
            ->sum('total_sales');

        $currentAverage = $currentMonthTotal / $currentDays;

        $lastDays = $lastMonthStart->diffInDays($lastMonthEnd) + 1;
        $lastDays = ($lastDays === 0) ? 1 : $lastDays;

        $lastMonthTotal = CashClosing::where('status', CashClosing::CLOSED)
            ->whereBetween('closing_date', [$lastMonthStart, $lastMonthEnd])
            ->sum('total_sales');

        $lastAverage = $lastMonthTotal / $lastDays;

        $percentageChange = 0;
        $isPositive = true;

        if ($lastAverage > 0) {
            $percentageChange = (($currentAverage - $lastAverage) / $lastAverage) * 100;
            $isPositive = $percentageChange >= 0;
        }

        return [
            'current_month_average' => number_format($currentAverage, 2, '.', ','),
            'last_month_average' => number_format($lastAverage, 2, '.', ','),
            'percentage_change' => number_format(abs($percentageChange), 1),
            'is_positive' => $isPositive,
        ];
    }


    private function getFormattedRates(): array
    {
        $rates = $this->resourceService->getAllExchangeRate();
        $formattedRates = [];
        foreach ($rates as $rate) {
            $formattedRates[$rate->currency_code] = (float) $rate->rate;
        }
        return $formattedRates;
    }

    public function getCashClosingsForMonthlySummary(array $dailyClosureIds): array
    {
        if (empty($dailyClosureIds)) {
            return ['summary' => collect(), 'global_total_sales' => 0.0];
        }

        // Subconsulta para obtener los totales históricos de las órdenes agrupadas por cierre de caja
        // Esto captura el valor real en USD que tenía cada moneda en el momento de la venta
        $ordersSubquery = DB::table('orders')
            ->where('status', Order::COMPLETED)
            ->select('cash_closing_id',
                DB::raw('SUM(CASE WHEN currency = "BS" THEN total_amount_usd ELSE 0 END) as total_bs_usd_hist'),
                DB::raw('SUM(CASE WHEN currency = "COP" THEN total_amount_usd ELSE 0 END) as total_cop_usd_hist'),
                DB::raw('SUM(CASE WHEN currency = "USD" THEN total_amount_usd ELSE 0 END) as total_usd_usd_hist')
            )
            ->groupBy('cash_closing_id');

        $sellerSummary = CashClosing::query()
            ->whereIn('daily_closure_id', $dailyClosureIds)
            ->join('users', 'users.id', '=', 'cash_closing.seller_id')
            ->leftJoinSub($ordersSubquery, 'order_totals', 'order_totals.cash_closing_id', '=', 'cash_closing.id')
            ->select(
                'cash_closing.seller_id',
                'users.username',
                DB::raw('COUNT(DISTINCT cash_closing.id) as cash_closures_count'),
                DB::raw('SUM(total_usd) as total_usd_seller_native'),
                DB::raw('SUM(total_cop) as total_cop_seller_native'),
                DB::raw('SUM(total_bs) as total_bs_seller_native'),
                DB::raw('SUM(total_sales) as total_sales_seller'),
                DB::raw('SUM(usd_credit) as total_credits_seller'),
                // Recogemos las sumas históricas del JOIN
                DB::raw('SUM(COALESCE(order_totals.total_bs_usd_hist, 0)) as total_bs_usd_hist'),
                DB::raw('SUM(COALESCE(order_totals.total_cop_usd_hist, 0)) as total_cop_usd_hist')
            )
            ->groupBy('cash_closing.seller_id', 'users.username')
            ->orderByDesc('total_sales_seller')
            ->get();

        $totalSalesBs = 0.0;
        $totalSalesUsd = 0.0;
        $totalSalesCop = 0.0;
        $totalSalesBsInUSD = 0.0;
        $totalSalesGlobalCopInUsd = 0.0;
        $totalSalesGlobal = 0.0;
        $totalSalesCredits = 0.0;

        $summaryData = $sellerSummary->map(function ($summary) use (&$totalSalesBs, &$totalSalesUsd, &$totalSalesCop, &$totalSalesBsInUSD, &$totalSalesGlobalCopInUsd, &$totalSalesGlobal, &$totalSalesCredits) {

            // Ya no usamos tasas actuales, usamos el valor histórico traído del JOIN
            $bsInUsd = (float) $summary->total_bs_usd_hist;
            $copInUsd = (float) $summary->total_cop_usd_hist;

            $totalSalesBs += (float) $summary->total_bs_seller_native;
            $totalSalesUsd += (float) $summary->total_usd_seller_native;
            $totalSalesCop += (float) $summary->total_cop_seller_native;
            $totalSalesBsInUSD += $bsInUsd;
            $totalSalesGlobalCopInUsd += $copInUsd;
            $totalSalesGlobal += (float) $summary->total_sales_seller;
            $totalSalesCredits += (float) $summary->total_credits_seller;

            return [
                'seller_id' => $summary->seller_id,
                'seller_name' => $summary->username,
                'closures_count' => $summary->cash_closures_count,
                'total_sales' => number_format((float)$summary->total_sales_seller, 2, ',', '.'),
                'total_usd' => number_format((float)$summary->total_usd_seller_native, 2, ',', '.'),
                'total_cop' => number_format((float)$summary->total_cop_seller_native, 0, ',', '.'),
                'total_bs' => number_format((float)$summary->total_bs_seller_native, 2, ',', '.'),
                'total_credits' => number_format((float)$summary->total_credits_seller, 2, ',', '.'),

                'total_bs_in_usd' => number_format((float)$bsInUsd, 2, ',', '.'),
                'total_cop_in_usd' => number_format((float)$copInUsd, 2, ',', '.'),
            ];
        });

        return [
            'summary' => $summaryData,
            'totalSalesBs' => number_format((float)$totalSalesBs, 2, ',', '.'),
            'totalSalesUsd' => number_format((float)$totalSalesUsd, 2, ',', '.'),
            'totalSalesCop' => number_format((float)$totalSalesCop, 0, ',', '.'),
            'totalSalesBsInUSD' => number_format((float)$totalSalesBsInUSD, 2, ',', '.'),
            'totalSalesGlobalCopInUsd' => number_format((float)$totalSalesGlobalCopInUsd, 2, ',', '.'),
            'totalSalesGlobal' => number_format((float)$totalSalesGlobal, 2, ',', '.'),
            'totalSalesCredits' => number_format((float)$totalSalesCredits, 2, ',', '.'),
        ];
    }

    public function getCashClosingsAllSellers(array $dailyClosureIds): \Illuminate\Support\Collection
    {
        $cashClosings = CashClosing::query()
            ->whereIn('daily_closure_id', $dailyClosureIds)
            ->with('seller')
            ->get();

        $groupedBySeller = $cashClosings->groupBy('seller_id');
        return $groupedBySeller;
    }

    /**
     * Registra un ingreso de efectivo por cuenta de terceros (ej. guía Zoom) en el turno abierto.
     */
    public function storeThirdPartyCollection(StoreThirdPartyCollectionRequest $request): CashThirdPartyCollection
    {
        $validated = $request->validated();
        $userId = Auth::id();

        $cashClosing = CashClosing::where('seller_id', $userId)
            ->where('status', CashClosing::OPEN)
            ->orderByDesc('id')
            ->first();

        if (!$cashClosing) {
            throw new Exception('No tienes una caja abierta para registrar recaudos de terceros.');
        }

        return DB::transaction(function () use ($cashClosing, $userId, $validated) {
            $collection = CashThirdPartyCollection::create([
                'cash_closing_id' => $cashClosing->id,
                'user_id' => $userId,
                'provider' => $validated['provider'],
                'reference' => trim($validated['reference']),
                'currency' => $validated['currency'],
                'payment_method' => $validated['payment_method'] ?? 'CASH',
                'amount' => $validated['amount'],
                'notes' => $validated['notes'] ?? null,
                'collected_at' => Carbon::now(),
            ]);

            $this->syncThirdPartyTotals($cashClosing->fresh());

            return $collection->load('user');
        });
    }

    /**
     * Elimina un recaudo de terceros del turno abierto actual.
     */
    public function deleteThirdPartyCollection(int $id): void
    {
        $userId = Auth::id();

        $collection = CashThirdPartyCollection::with('cashClosing')->findOrFail($id);
        $cashClosing = $collection->cashClosing;

        if (!$cashClosing || $cashClosing->status !== CashClosing::OPEN) {
            throw new Exception('No se puede eliminar un recaudo de una caja ya cerrada.');
        }

        if ((int) $cashClosing->seller_id !== (int) $userId) {
            throw new Exception('No tienes permiso para eliminar este recaudo.');
        }

        DB::transaction(function () use ($collection, $cashClosing) {
            $collection->delete();
            $this->syncThirdPartyTotals($cashClosing->fresh());
        });
    }

    /**
     * Recalcula los totales de efectivo de terceros en CashClosing y actualiza el efectivo a entregar.
     */
    protected function syncThirdPartyTotals(CashClosing $cashClosing): void
    {
        $sums = CashThirdPartyCollection::where('cash_closing_id', $cashClosing->id)
            ->where('payment_method', 'CASH')
            ->select('currency', DB::raw('SUM(amount) as total'))
            ->groupBy('currency')
            ->pluck('total', 'currency');

        $cashClosing->usd_third_party_cash = (float) ($sums['USD'] ?? 0);
        $cashClosing->cop_third_party_cash = (float) ($sums['COP'] ?? 0);
        $cashClosing->bs_third_party_cash = (float) ($sums['BS'] ?? 0);
        $cashClosing->recalculateTotals();
    }

    /**
     * Reasigna la fecha de un cierre de caja (para cierres atrasados) y reajusta su vínculo diario.
     */
    public function updateClosingDate(int $cashClosingId, string $closingDate): CashClosing
    {
        return DB::transaction(function () use ($cashClosingId, $closingDate) {
            /** @var CashClosing $cashClosing */
            $cashClosing = CashClosing::lockForUpdate()->findOrFail($cashClosingId);

            $timePart = $cashClosing->closing_date
                ? Carbon::parse($cashClosing->closing_date)->format('H:i:s')
                : '12:00:00';
            $targetDay = Carbon::parse($closingDate)->format('Y-m-d');
            $newClosingDateTime = Carbon::parse("{$targetDay} {$timePart}");

            $previousDailyId = $cashClosing->daily_closure_id;
            $targetDaily = DailyCashClosure::whereDate('created_at', $targetDay)
                ->orderByDesc('id')
                ->first();

            // Si no existe cierre diario consolidado para la fecha destino, crearlo automáticamente
            if (!$targetDaily) {
                $targetDaily = DailyCashClosure::create([
                    'total_sales' => 0,
                    'total_usd' => 0,
                    'total_cop' => 0,
                    'total_bs' => 0,
                    'bs_card' => 0,
                    'bs_cash' => 0,
                    'bs_card_debito' => 0,
                    'bs_card_credit' => 0,
                    'bs_transfer' => 0,
                    'bs_mobile' => 0,
                    'bs_biopago' => 0,
                    'usd_cash' => 0,
                    'usd_transfer' => 0,
                    'usd_paypal' => 0,
                    'usd_binance' => 0,
                    'cop_cash' => 0,
                    'cop_transfer' => 0,
                    'cop_spare' => 0,
                    'usd_delivered' => 0,
                    'usd_third_party_cash' => 0,
                    'cop_delivered' => 0,
                    'cop_third_party_cash' => 0,
                    'bs_delivered' => 0,
                    'bs_third_party_cash' => 0,
                    'total_credits' => 0,
                    'total_payment_credit' => 0,
                    'total_delivery' => 0,
                    'created_at' => $newClosingDateTime,
                    'updated_at' => $newClosingDateTime,
                ]);
            }

            $newDailyId = $targetDaily->id;

            $cashClosing->update([
                'closing_date' => $newClosingDateTime,
                'daily_closure_id' => $newDailyId,
            ]);

            if ($previousDailyId && (int) $previousDailyId !== (int) $newDailyId) {
                $prevDaily = DailyCashClosure::find($previousDailyId);
                if ($prevDaily) {
                    $this->recalculateDailyClosureTotals($prevDaily);
                }
            }

            if ($targetDaily) {
                $this->recalculateDailyClosureTotals($targetDaily);
            }

            return $cashClosing->fresh(['seller']);
        });
    }

    /**
     * Recalcula los totales consolidados de un cierre diario a partir de sus cierres de vendedor asociados.
     */
    protected function recalculateDailyClosureTotals(DailyCashClosure $dailyClosure): void
    {
        $cashClosings = CashClosing::where('daily_closure_id', $dailyClosure->id)->get();

        $dailyInstance = new DailyCashClosure();
        $totalCopPayUsd = $dailyInstance->getTotalCopPaymentInUsd($cashClosings);
        $totalBsPayUsd = $dailyInstance->getTotalBsPaymentInUsd($cashClosings);
        $totalCopDelUsd = $dailyInstance->getTotalCopDeliveryInUsd($cashClosings);
        $totalBsDelUsd = $dailyInstance->getTotalBsDeliveryInUsd($cashClosings);

        $dailyBsSum = (float) $cashClosings->sum('bs_cash')
            + (float) $cashClosings->sum('bs_card_debito')
            + (float) $cashClosings->sum('bs_card_credit')
            + (float) $cashClosings->sum('bs_transfer')
            + (float) $cashClosings->sum('bs_mobile')
            + (float) $cashClosings->sum('bs_biopago');

        $dailyClosure->update([
            'total_sales' => $cashClosings->sum('total_sales'),
            'total_usd' => $cashClosings->sum('total_usd'),
            'total_cop' => $cashClosings->sum('total_cop'),
            'total_bs' => $dailyBsSum > 0 ? $dailyBsSum : $cashClosings->sum('total_bs'),
            'bs_card' => $cashClosings->sum('bs_card_debito') + $cashClosings->sum('bs_card_credit'),
            'bs_cash' => $cashClosings->sum('bs_cash'),
            'bs_card_debito' => $cashClosings->sum('bs_card_debito'),
            'bs_card_credit' => $cashClosings->sum('bs_card_credit'),
            'bs_transfer' => $cashClosings->sum('bs_transfer'),
            'bs_mobile' => $cashClosings->sum('bs_mobile'),
            'bs_biopago' => $cashClosings->sum('bs_biopago'),
            'usd_cash' => $cashClosings->sum('usd_cash'),
            'usd_transfer' => $cashClosings->sum('usd_transfer'),
            'usd_paypal' => $cashClosings->sum('usd_paypal'),
            'usd_binance' => $cashClosings->sum('usd_binance'),
            'cop_cash' => $cashClosings->sum('cop_cash'),
            'cop_transfer' => $cashClosings->sum('cop_transfer'),
            'cop_spare' => $cashClosings->sum('cop_spare'),
            'usd_delivered' => $cashClosings->sum('usd_delivered'),
            'usd_third_party_cash' => $cashClosings->sum('usd_third_party_cash'),
            'cop_delivered' => $cashClosings->sum('cop_delivered'),
            'cop_third_party_cash' => $cashClosings->sum('cop_third_party_cash'),
            'bs_delivered' => $cashClosings->sum('bs_delivered'),
            'bs_third_party_cash' => $cashClosings->sum('bs_third_party_cash'),
            'total_credits' => $cashClosings->sum('usd_credit'),
            'total_payment_credit' => $cashClosings->sum('usd_transfer_payment_credit')
                + $cashClosings->sum('usd_cash_payment_credit')
                + $cashClosings->sum('usd_paypal_payment_credit')
                + $cashClosings->sum('usd_binance_payment_credit')
                + $totalCopPayUsd
                + $totalBsPayUsd,
            'total_delivery' => $totalCopDelUsd
                + $cashClosings->sum('usd_delivered')
                + $cashClosings->sum('usd_transfer')
                + $cashClosings->sum('usd_paypal')
                + $cashClosings->sum('usd_binance')
                + $totalBsDelUsd,
        ]);
    }

    /**
     * Elimina un cierre diario consolidado desvinculando primero sus cierres de vendedor.
     */
    public function deleteDailyClosure(int $dailyClosureId): void
    {
        DB::transaction(function () use ($dailyClosureId) {
            $dailyClosure = DailyCashClosure::lockForUpdate()->findOrFail($dailyClosureId);

            CashClosing::where('daily_closure_id', $dailyClosure->id)
                ->update(['daily_closure_id' => null]);

            $dailyClosure->delete();
        });
    }

    /**
     * Corrige un cierre individual con saldo negativo en USD o COP causado por vueltos duplicados o fantasma.
     */
    public function repairNegativeUsdClosing(int $cashClosingId, bool $dryRun = false): array
    {
        $executor = function () use ($cashClosingId, $dryRun): array {
            /** @var CashClosing $cashClosing */
            $cashClosing = CashClosing::lockForUpdate()->findOrFail($cashClosingId);

            $before = [
                'usd_cash' => round((float) $cashClosing->usd_cash, 2),
                'usd_cash_payment_credit' => round((float) $cashClosing->usd_cash_payment_credit, 2),
                'usd_delivered' => round((float) $cashClosing->usd_delivered, 2),
                'cop_cash' => round((float) $cashClosing->cop_cash, 2),
                'cop_cash_payment_credit' => round((float) $cashClosing->cop_cash_payment_credit, 2),
                'cop_delivered' => round((float) $cashClosing->cop_delivered, 2),
                'diff_usd' => round((float) ($cashClosing->diff_usd ?? 0), 2),
            ];

            $copRate = (float) ($this->resourceService->getExchangeRate('COPC') ?: ($this->resourceService->getExchangeRate('COP') ?: 0));
            $orders = $cashClosing->orders()->where('status', Order::COMPLETED)->get();

            $realUsdCash = 0.0;
            $realCopCash = 0.0;
            $fixedOrdersCount = 0;

            foreach ($orders as $order) {
                $payments = is_array($order->payment_methods)
                    ? $order->payment_methods
                    : (json_decode((string) ($order->payment_methods ?? '[]'), true) ?: []);

                $orderCurrency = strtoupper((string) ($order->currency ?? 'USD'));
                $orderTotal = (float) ($order->total_amount ?? 0);
                $hasUsdCashPayment = false;

                foreach ($payments as $payment) {
                    $method = strtolower((string) ($payment['method'] ?? ''));
                    $payCurr = strtoupper((string) ($payment['currency'] ?? $orderCurrency));
                    $amount = (float) ($payment['amount'] ?? 0);

                    if ($amount <= 0) {
                        continue;
                    }

                    if ($method === 'cash_usd' || ($method === 'cash' && $payCurr === 'USD')) {
                        $realUsdCash += $amount;
                        $hasUsdCashPayment = true;
                    } elseif ($method === 'cash_cop' || ($method === 'cash' && $payCurr === 'COP')) {
                        // Regla 10: en ventas COP se suma el neto de la orden sin restar vueltos en COP
                        if ($orderCurrency === 'COP') {
                            $copPortion = (count($payments) === 1 || $amount >= $orderTotal)
                                ? $orderTotal
                                : min($amount, $orderTotal);
                            $realCopCash += $copPortion;
                        } else {
                            $realCopCash += $amount;
                        }
                    }
                }

                $deliveredUsd = (float) ($order->change_delivered_usd ?? 0);
                $deliveredCop = (float) ($order->change_delivered_cop ?? 0);
                $deliveredBs = (float) ($order->change_delivered_bs ?? 0);
                $moneyReturns = (float) ($order->money_returns ?? 0);

                if ($deliveredUsd > 0) {
                    // Detectar si el vuelto en USD duplica un vuelto entregado en COP o corresponde a una venta en COP/BS sin cobro USD
                    $isDuplicateCopChange = $deliveredCop > 0
                        && $copRate > 0
                        && abs($deliveredCop - ($deliveredUsd * $copRate)) <= max(200.0, $deliveredCop * 0.15);

                    $isPhantomNonUsdChange = !$hasUsdCashPayment
                        && in_array($orderCurrency, ['COP', 'BS'], true)
                        && $deliveredCop == 0.0
                        && $deliveredBs == 0.0;

                    if ($isDuplicateCopChange || $isPhantomNonUsdChange) {
                        $fixedOrdersCount++;
                        if (!$dryRun) {
                            $order->change_delivered_usd = 0.0;
                            $order->save();
                        }
                    } else {
                        $realUsdCash -= $deliveredUsd;
                    }
                } elseif ($deliveredCop == 0.0 && $deliveredBs == 0.0 && $orderCurrency === 'USD' && $moneyReturns > 0 && $moneyReturns <= 100.0) {
                    // Compatibilidad para órdenes USD históricas con vuelto directo en dólares
                    $realUsdCash -= $moneyReturns;
                }
            }

            // Reconstruir abonos de crédito en efectivo USD/COP para evitar negativos por vueltos cruzados
            $creditPayments = $cashClosing->creditPayments()
                ->where(function ($q) {
                    $q->whereNull('voided_at')
                      ->orWhere('status', 'approved');
                })
                ->get();

            $realUsdCashCredit = 0.0;
            $realCopCashCredit = 0.0;
            foreach ($creditPayments as $cp) {
                $cpMethods = is_array($cp->method_Payment)
                    ? $cp->method_Payment
                    : (json_decode((string) ($cp->method_Payment ?? '[]'), true) ?: []);

                $cpHasUsdCash = false;
                foreach ($cpMethods as $pay) {
                    $method = strtolower((string) ($pay['method'] ?? ''));
                    $amount = (float) ($pay['amount'] ?? 0);
                    if ($method === 'cash_usd' && $amount > 0) {
                        $realUsdCashCredit += $amount;
                        $cpHasUsdCash = true;
                    } elseif ($method === 'cash_cop' && $amount > 0) {
                        $realCopCashCredit += $amount;
                    }
                }

                $cpChangeUsd = (float) ($cp->change_amount_usd ?? 0);
                $cpChangeCop = (float) ($cp->change_amount_cop ?? 0);
                $cpChangeBs = (float) ($cp->change_delivered_bs ?? 0);

                if ($cpChangeUsd > 0 && $cpHasUsdCash && $cpChangeCop == 0.0 && $cpChangeBs == 0.0) {
                    $realUsdCashCredit -= $cpChangeUsd;
                }
            }

            $hadNegativeUsd = $before['usd_cash'] < 0 || $before['usd_delivered'] < 0 || $before['usd_cash_payment_credit'] < 0;
            $hadNegativeCop = $before['cop_cash'] < 0 || $before['cop_delivered'] < 0 || $before['cop_cash_payment_credit'] < 0;

            $newUsdCash = ($hadNegativeUsd || $fixedOrdersCount > 0)
                ? round($realUsdCash, 2)
                : $before['usd_cash'];
            $newUsdCashCredit = $before['usd_cash_payment_credit'] < 0
                ? max(0.0, round($realUsdCashCredit, 2))
                : $before['usd_cash_payment_credit'];

            $newCopCash = $hadNegativeCop
                ? max(0.0, round($realCopCash, 2))
                : $before['cop_cash'];
            $newCopCashCredit = $before['cop_cash_payment_credit'] < 0
                ? max(0.0, round($realCopCashCredit, 2))
                : $before['cop_cash_payment_credit'];

            $newUsdDelivered = round($newUsdCash + $newUsdCashCredit + (float) ($cashClosing->usd_third_party_cash ?? 0), 2);
            $newCopDelivered = round($newCopCash + $newCopCashCredit + (float) ($cashClosing->cop_spare ?? 0) + (float) ($cashClosing->cop_third_party_cash ?? 0), 2);

            $changed = abs($newUsdCash - $before['usd_cash']) >= 0.01
                || abs($newUsdCashCredit - $before['usd_cash_payment_credit']) >= 0.01
                || abs($newUsdDelivered - $before['usd_delivered']) >= 0.01
                || abs($newCopCash - $before['cop_cash']) >= 0.01
                || abs($newCopCashCredit - $before['cop_cash_payment_credit']) >= 0.01
                || abs($newCopDelivered - $before['cop_delivered']) >= 0.01
                || $fixedOrdersCount > 0;

            $after = [
                'usd_cash' => $newUsdCash,
                'usd_cash_payment_credit' => $newUsdCashCredit,
                'usd_delivered' => $newUsdDelivered,
                'cop_cash' => $newCopCash,
                'cop_cash_payment_credit' => $newCopCashCredit,
                'cop_delivered' => $newCopDelivered,
                'diff_usd' => $before['diff_usd'],
            ];

            if (!$dryRun && $changed) {
                $cashClosing->usd_cash = $newUsdCash;
                $cashClosing->usd_cash_payment_credit = $newUsdCashCredit;
                $cashClosing->cop_cash = $newCopCash;
                $cashClosing->cop_cash_payment_credit = $newCopCashCredit;

                // Recalcular diferencia USD en cierre ciego si existe declaración previa
                if ($cashClosing->declared_usd !== null) {
                    $sysUsd = $newUsdCash + $newUsdCashCredit + (float) ($cashClosing->usd_third_party_cash ?? 0);
                    $newDiffUsd = round((float) $cashClosing->declared_usd - $sysUsd, 2);
                    $cashClosing->diff_usd = $newDiffUsd;
                    $after['diff_usd'] = $newDiffUsd;

                    if (abs($newDiffUsd) < 0.01) {
                        $mismatches = is_string($cashClosing->blind_mismatches)
                            ? (json_decode($cashClosing->blind_mismatches, true) ?: [])
                            : ($cashClosing->blind_mismatches ?? []);
                        $cashClosing->blind_mismatches = json_encode(array_values(array_filter(
                            is_array($mismatches) ? $mismatches : [],
                            fn ($m) => $m !== 'usd'
                        )));
                    }
                }

                // Recalcular totales respetando la regla inmutable de cop_delivered
                $cashClosing->recalculateTotals();

                if ($cashClosing->daily_closure_id) {
                    $dailyClosure = DailyCashClosure::find($cashClosing->daily_closure_id);
                    if ($dailyClosure) {
                        $this->recalculateDailyClosureTotals($dailyClosure);
                    }
                }

                if ($cashClosing->status === CashClosing::CLOSED && $cashClosing->daily_closure_id) {
                    $this->generateClosingTransactions($cashClosing);
                }

                $after['usd_delivered'] = round((float) $cashClosing->usd_delivered, 2);
                $after['cop_delivered'] = round((float) $cashClosing->cop_delivered, 2);
            }

            return [
                'closing_id' => $cashClosing->id,
                'fixed_orders' => $fixedOrdersCount,
                'changed' => $changed,
                'before' => $before,
                'after' => $after,
            ];
        };

        return $dryRun ? $executor() : DB::transaction($executor);
    }

    /**
     * Corrige todos los cierres individuales asociados a un cierre diario que presenten USD o COP negativo.
     */
    public function repairNegativeUsdDailyClosure(int $dailyClosureId, bool $dryRun = false): array
    {
        $executor = function () use ($dailyClosureId, $dryRun): array {
            /** @var DailyCashClosure $dailyClosure */
            $dailyClosure = DailyCashClosure::lockForUpdate()->with('cashClosings')->findOrFail($dailyClosureId);

            $results = [];
            $fixedOrdersTotal = 0;

            foreach ($dailyClosure->cashClosings as $closing) {
                $hasNegUsd = (float) $closing->usd_cash < 0 || (float) $closing->usd_delivered < 0 || (float) $closing->usd_cash_payment_credit < 0;
                $hasNegCop = (float) $closing->cop_cash < 0 || (float) $closing->cop_delivered < 0 || (float) $closing->cop_cash_payment_credit < 0;
                if ($hasNegUsd || $hasNegCop) {
                    $res = $this->repairNegativeUsdClosing((int) $closing->id, $dryRun);
                    $results[] = $res;
                    $fixedOrdersTotal += (int) $res['fixed_orders'];
                }
            }

            if (!$dryRun) {
                $this->recalculateDailyClosureTotals($dailyClosure);
            }

            return [
                'daily_closure_id' => $dailyClosure->id,
                'repaired_closings' => count($results),
                'fixed_orders' => $fixedOrdersTotal,
                'details' => $results,
            ];
        };

        return $dryRun ? $executor() : DB::transaction($executor);
    }

}
