<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\CashClosure\CashClosureActionService;
use App\Services\CashClosure\CashClosureQueryService;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\CashClosureExport;
use App\Http\Requests\CashClosure\CloseCashClosureRequest;
use App\Http\Requests\CashClosure\ConfirmReferenceRequest;
use App\Http\Requests\CashClosure\GeneratePdfReportRequest;
use App\Http\Requests\CashClosure\StoreThirdPartyCollectionRequest;
use App\Http\Requests\CashClosure\UpdateBlindAmountsRequest;
use App\Http\Requests\Finances\DeleteDailyClosureRequest;
use App\Http\Requests\Finances\FixNegativeUsdClosureRequest;
use App\Http\Requests\Finances\GenerateMissingDailyClosuresRequest;
use App\Http\Requests\Finances\UpdateCashClosingDateRequest;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use App\Models\Order;
use App\Http\Resources\Finances\CashClosingResource;
use App\Http\Resources\Finances\CashThirdPartyCollectionResource;
use App\Http\Resources\Finances\DailyCashClosureResource;

class CashClosureController extends Controller
{

    public function __construct(
        private CashClosureActionService $cashClosureActionService,
        private CashClosureQueryService $cashClosureQueryService,
    ) {
    }

    public function getCashClosure(Request $request)
    {
        $query = $this->cashClosureActionService->allCashClosing($request);
        return $query;
    }

    public function getClosingHistory(Request $request)
    {
        $query = $this->cashClosureQueryService->getFilteredQuery($request);
        $perPage = $request->input('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = $query->get();
            return response()->json(['data' => CashClosingResource::collection($items), 'total' => $items->count()]);
        }
        $paginatedResult = $query->paginate($perPage);
        return response()->json(['data' => CashClosingResource::collection($paginatedResult->items()), 'total' => $paginatedResult->total()]);
    }


    public function pdf($html)
    {
        $html = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ñ', 'Á', 'É', 'Í', 'Ó', 'Ú', 'Ñ', '°'],
            [
                '&aacute;',
                '&eacute;',
                '&iacute;',
                '&oacute;',
                '&uacute;',
                '&ntilde;',
                '&Aacute;',
                '&Eacute;',
                '&Iacute;',
                '&Oacute;',
                '&Uacute;',
                '&Ntilde;',
                '&deg;'
            ],
            $html
        );
        $pdf = Pdf::loadHtml($html, 'UTF-8');
        $pdf->setOptions([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'defaultFont' => 'DejaVu Sans',
        ]);
        return $pdf;
    }

    public function generate(GeneratePdfReportRequest $request)
    {
        $pdf = $this->pdf($request->input('html'));
        $filename = $request->input('filename') ?: 'reporte.pdf';
        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function closeCash(CloseCashClosureRequest $request)
    {
        return $this->cashClosureActionService->closeCashClosing($request);
    }

    public function getCashClosureOrders(Request $request)
    {
        try {
            $query = $this->cashClosureQueryService->getFilteredQueryOrder($request);
        } catch (ModelNotFoundException $e) {
            return response()->json(['data' => [], 'total' => 0]);
        }

        $perPage = $request->input('itemsPerPage', 10);

        $isBlind = !empty(\App\Models\GeneralSetting::first()?->blind_cash_closure);

        if ($perPage < 1) {
            $items = $query->get();
            if ($isBlind) {
                $items->transform(function ($order) {
                    $order->total_amount = '***';
                    return $order;
                });
            }
            return response()->json(['data' => $items, 'total' => $items->count()]);
        }
        $paginatedResult = $query->paginate($perPage);
        if ($isBlind) {
            $paginatedResult->getCollection()->transform(function ($order) {
                $order->total_amount = '***';
                return $order;
            });
        }
        return response()->json(['data' => $paginatedResult->items(), 'total' => $paginatedResult->total()]);
    }

    public function getSummarysales()
    {
        $summaryData = $this->cashClosureActionService->getMonthlySalesSummaryData();
        return response()->json($summaryData);
    }

    public function getDailyCashTable(Request $request)
    {
        $query = $this->cashClosureQueryService->getFilteredQueryDaily($request);
        $perPage = $request->input('itemsPerPage', 10);

        if ($perPage < 1) {
            $items = $query->get();
            return response()->json(['data' => DailyCashClosureResource::collection($items), 'total' => $items->count()]);
        }
        
        $paginatedResult = $query->paginate($perPage);
        return response()->json(['data' => DailyCashClosureResource::collection($paginatedResult->items()), 'total' => $paginatedResult->total()]);
    }

    public function getMonthlyCashTable(Request $request)
    {
        $query = $this->cashClosureQueryService->getFilteredQueryMonthly($request);
        $perPage = (int) $request->input('itemsPerPage', 10);
        $page = (int) $request->input('page', 1);
        $offset = ($page - 1) * $perPage;
        $itemsForCurrentPage = $query->slice($offset, $perPage)->values();
        $paginatedResult = new LengthAwarePaginator(
            $itemsForCurrentPage,
            $query->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        return response()->json([
            'data' => $paginatedResult->items(),
            'total' => $paginatedResult->total()
        ]);
    }
    public function getSellerCashTable(Request $request)
    {
       
        $query = $this->cashClosureQueryService->getFilteredQuerySellerCash($request);
        $perPage = $request->input('itemsPerPage', 10);
        
        if ($perPage < 1) {
            $items = $query->get();
            return response()->json(['data' => CashClosingResource::collection($items), 'total' => $items->count()]);
        }
        $paginatedResult = $query->paginate($perPage);
        return response()->json(['data' => CashClosingResource::collection($paginatedResult->items()), 'total' => $paginatedResult->total()]);
    }

    public function getThirdPartyCollections(Request $request)
    {
        $query = $this->cashClosureQueryService->getThirdPartyCollectionsQuery();
        if (is_null($query)) {
            return response()->json(['data' => [], 'total' => 0]);
        }

        $items = $query->get();

        return response()->json([
            'data' => CashThirdPartyCollectionResource::collection($items),
            'total' => $items->count(),
        ]);
    }

    public function storeThirdPartyCollection(StoreThirdPartyCollectionRequest $request)
    {
        try {
            $collection = $this->cashClosureActionService->storeThirdPartyCollection($request);

            return response()->json([
                'success' => true,
                'message' => 'Recaudo registrado en caja correctamente.',
                'data' => new CashThirdPartyCollectionResource($collection),
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function deleteThirdPartyCollection(int $id)
    {
        try {
            $this->cashClosureActionService->deleteThirdPartyCollection($id);

            return response()->json([
                'success' => true,
                'message' => 'Recaudo eliminado de la caja.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function show(int $id)
    {
        $cashClosing = \App\Models\CashClosing::with([
            'seller',
            'orders' => function ($query) {
                $query->where('status', 'Completed')->with(['client', 'details.product', 'details.dish', 'details.court']);
            },
            'creditPayments.client',
            'thirdPartyCollections.user',
        ])->findOrFail($id);

        return new CashClosingResource($cashClosing);
    }

    /**
     * Reasigna la fecha de cierre de un cierre de caja (acción administrativa para cierres atrasados).
     */
    public function updateClosingDate(UpdateCashClosingDateRequest $request, int $id)
    {
        $cashClosing = $this->cashClosureActionService->updateClosingDate(
            $id,
            $request->validated()['closing_date']
        );

        return response()->json([
            'message' => 'Fecha de cierre actualizada correctamente.',
            'data' => new CashClosingResource($cashClosing),
        ]);
    }

    /**
     * Elimina un cierre diario consolidado (solo administradores).
     */
    public function deleteDailyClosure(DeleteDailyClosureRequest $request, int $id)
    {
        $this->cashClosureActionService->deleteDailyClosure($id);

        return response()->json([
            'message' => 'Cierre diario eliminado correctamente.',
        ]);
    }

    public function downloadDirectPdf(Request $request, int $id)
    {
        $cashClosing = \App\Models\CashClosing::with([
            'seller',
            'orders' => function ($query) {
                $query->where('status', 'Completed')->with(['client', 'details.product', 'details.dish', 'details.court']);
            },
            'creditPayments.client',
        ])->findOrFail($id);

        $setting = \App\Models\GeneralSetting::first();
        $logoBase64 = '';

        if (!empty($setting?->app_logo)) {
            $rawLogo = $setting->app_logo;
            if (str_starts_with($rawLogo, 'data:image')) {
                $logoBase64 = $rawLogo;
            } else {
                $cleanPath = ltrim($rawLogo, '/\\');
                $possiblePaths = [
                    public_path($cleanPath),
                    storage_path('app/public/' . preg_replace('#^storage/#', '', $cleanPath)),
                    public_path('storage/' . preg_replace('#^storage/#', '', $cleanPath)),
                ];
                foreach ($possiblePaths as $p) {
                    if (file_exists($p) && is_file($p)) {
                        $type = pathinfo($p, PATHINFO_EXTENSION);
                        $data = file_get_contents($p);
                        $logoBase64 = 'data:image/' . ($type === 'svg' ? 'svg+xml' : $type) . ';base64,' . base64_encode($data);
                        break;
                    }
                }
            }
        }

        $pdf = Pdf::loadView('exports.cash-closure-report', [
            'cashClosing' => $cashClosing,
            'setting' => $setting,
            'logoBase64' => $logoBase64,
        ])->setPaper('letter', 'portrait')
          ->setOptions([
              'isRemoteEnabled' => false,
              'isHtml5ParserEnabled' => true,
              'defaultFont' => 'DejaVu Sans',
          ]);

        $filename = "Cierre-Caja-{$cashClosing->id}.pdf";
        // Permitir visualización e impresión directa en hoja blanca cuando se solicita ?inline=1
        $disposition = $request->boolean('inline') ? 'inline' : 'attachment';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
        ]);
    }

    public function getmonthlyCashclosing(Request $request)
    {
        $dailyClosureIds = $request->input('closingMonthlyIds', []);
        $cashClosings = $this->cashClosureActionService->getCashClosingsForMonthlySummary($dailyClosureIds);
        return response()->json([
            'data' => $cashClosings
        ]);
    }

    public function downloadReport(Request $request)
    {
        $filename = $request->input('filename') . now()->format('Y_m_d_His') . '.pdf';
        $pdf = $this->pdf($request->input('html_content'));
        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ]);
    }

    public function printdReport(Request $request)
    {
        $filename = $request->input('filename') . now()->format('Y_m_d_His') . '.pdf';
        $pdf = $this->pdf($request->input('html_content'));
        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    public function getmonthlyCashclosingAllSellers(Request $request)
    {
        $dailyClosureIds = $request->input('closingMonthlyIds', []);
        $cashClosings = $this->cashClosureActionService->getCashClosingsAllSellers($dailyClosureIds);
        return response()->json([
            'data' => CashClosingResource::collection($cashClosings)
        ]);
    }

    public function getSellersWithClosures()
    {
        $sellers = $this->cashClosureQueryService->getSellersWithClosures();
        return response()->json($sellers);
    }

    public function confirmReference(ConfirmReferenceRequest $request)
    {
        $order = Order::findOrFail($request->order_id);
        // Obtenemos los métodos de pago crudos (sin filtros del accessor)
        $rawPaymentMethods = $order->getRawOriginal('payment_methods');
        $paymentMethods = is_string($rawPaymentMethods) ? json_decode($rawPaymentMethods, true) : ($rawPaymentMethods ?? []);
        
        $updated = false;
        
        // Normalizamos el código buscado (Mayúsculas y sin espacios)
        $searchRef = strtoupper(preg_replace('/\s+/', '', (string)$request->reference_code));

        foreach ($paymentMethods as &$method) {
            // Normalizamos el código actual del mismo modo para una comparación infalible
            $currentRef = isset($method['reference']) ? strtoupper(preg_replace('/\s+/', '', (string)$method['reference'])) : null;
            
            if ($currentRef === $searchRef) {
                $method['is_confirmed'] = true;
                $updated = true;
                break;
            }
        }

        if ($updated) {
            // Persistencia de "Hierro": Usamos DB::table para saltar accessors y cache de Eloquent
            \Illuminate\Support\Facades\DB::table('orders')
                ->where('id', $order->id)
                ->update(['payment_methods' => json_encode($paymentMethods)]);

            return response()->json([
                'status' => 'success',
                'message' => 'Referencia confirmada con éxito'
            ]);
        }

        \Illuminate\Support\Facades\Log::warning("No se encontró coincidencia para: {$searchRef} en los métodos de la Orden #{$order->id}");

        return response()->json([
            'status' => 'error',
            'message' => 'Referencia no encontrada'
        ], 404);
    }

    public function updateBlindAmounts(UpdateBlindAmountsRequest $request)
    {
        $cashClosing = \App\Models\CashClosing::findOrFail($request->id);

        $decCop = (float) ($request->declared_cop ?? 0);
        $decCopTransfer = (float) ($request->declared_cop_transfer ?? 0);
        $decUsd = (float) ($request->declared_usd ?? 0);
        $decCredit = (float) ($request->declared_credit ?? 0);
        $decBsMobile = (float) ($request->declared_bs_mobile ?? 0);
        $decBsCard = (float) ($request->declared_bs_card ?? 0);

        // Recalcular discrepancias con el sistema actual (efectivo teórico neto real esperado)
        $sysCop = (float) ($cashClosing->cop_cash + ($cashClosing->cop_cash_payment_credit ?? 0));
        $sysCopTransfer = (float) $cashClosing->cop_transfer;
        $sysUsd = (float) ($cashClosing->usd_cash + ($cashClosing->usd_cash_payment_credit ?? 0));
        $sysCredit = (float) $cashClosing->usd_credit;
        $sysBsMobile = (float) ($cashClosing->bs_transfer + $cashClosing->bs_mobile);
        $sysBsCard = (float) ($cashClosing->bs_card_debito + $cashClosing->bs_card_credit);

        // Si se editó COP, el sobrante y totales en COP podrían cambiar.
        $diffCop = round($decCop - $sysCop, 2);
        $sobrante = max(0.0, $diffCop);
        
        $updateData = [
            'declared_cop' => $decCop,
            'declared_cop_transfer' => $decCopTransfer,
            'declared_usd' => $decUsd,
            'declared_credit' => $decCredit,
            'declared_bs_mobile' => $decBsMobile,
            'declared_bs_card' => $decBsCard,
            'cop_spare' => $sobrante,
            'cop_delivered' => $decCop,
            'diff_cop' => $diffCop,
        ];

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

        $cashClosing->update($updateData);
        $cashClosing->recalculateTotals();

        return response()->json([
            'status' => 'success',
            'message' => 'Cierre ciego actualizado y recalculado correctamente',
            'data' => $cashClosing->refresh()
        ]);
    }

    /**
     * Corrige un cierre de caja individual que presente saldo negativo en USD.
     */
    public function fixNegativeUsdClosing(FixNegativeUsdClosureRequest $request, int $id)
    {
        $result = $this->cashClosureActionService->repairNegativeUsdClosing($id);
        $cashClosing = \App\Models\CashClosing::with('seller')->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'message' => 'Cierre de caja corregido correctamente.',
            'repair' => $result,
            'data' => new CashClosingResource($cashClosing),
        ]);
    }

    /**
     * Corrige todos los cierres individuales con USD negativo asociados a un cierre diario.
     */
    public function fixNegativeUsdDailyClosure(FixNegativeUsdClosureRequest $request, int $id)
    {
        $result = $this->cashClosureActionService->repairNegativeUsdDailyClosure($id);
        $dailyClosure = \App\Models\DailyCashClosure::with(['cashClosings.seller'])->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'message' => 'Cierre diario corregido correctamente.',
            'repair' => $result,
            'data' => new DailyCashClosureResource($dailyClosure),
        ]);
    }

    /**
     * Genera los cierres diarios consolidados faltantes de días pendientes.
     */
    public function generateMissingDailyClosures(GenerateMissingDailyClosuresRequest $request)
    {
        $includeToday = (bool) $request->boolean('include_today', false);
        $result = $this->cashClosureActionService->closePendingDailyClosures($includeToday, false);

        return response()->json([
            'status' => 'success',
            'message' => $result['processed_count'] > 0
                ? "Se consolidaron {$result['processed_count']} cierre(s) diario(s) faltante(s)."
                : 'No había cierres diarios pendientes por consolidar.',
            'data' => $result,
        ]);
    }
}
