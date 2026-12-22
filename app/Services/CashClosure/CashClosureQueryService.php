<?php

declare(strict_types=1);

namespace App\Services\CashClosure;

use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use App\Models\CashClosing;
use App\Models\CashThirdPartyCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Relations\Relation;
use App\Models\Order;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Models\DailyCashClosure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;

class CashClosureQueryService
{

    private function getBaseQuery(): Builder
    {
        $sellerId = Auth::id();

        if (!$sellerId) {
            return CashClosing::query()->whereRaw('1 = 0');
        }

        // Sin eager loading de órdenes: la tabla sólo muestra ID y fecha.
        // Las órdenes se cargan por separado al imprimir/descargar (printCash/downloadCash).
        return CashClosing::query()
            ->where('seller_id', $sellerId)
            ->where('status', CashClosing::CLOSED);
    }


    private function applySorting(Builder $query, ?string $sortBy, string $orderBy): Builder
    {
        if (empty($sortBy)) {
            return $query->orderBy('id', 'desc');
        }

        switch ($sortBy) {
            case 'id':
                return $query->orderBy('id', $orderBy);
            case 'date':
                return $query->orderBy('closing_date', $orderBy);
        }

        return $query;
    }

    public function getFilteredQuery(Request $request): Builder
    {

        $query = $this->getBaseQuery();

        $query = $this->applySorting(
            $query,
            $request->input('sortBy'),
            $request->input('orderBy', 'desc')
        );

        return $query;
    }


    private function getBaseQueryOrder(): ?CashClosing
    {
        $sellerId = Auth::id();
        // $sellerId = 2;
        return CashClosing::where('seller_id', $sellerId)
            ->where('status', CashClosing::OPEN)
            ->first();
    }


    private function applyOrderSorting(Relation $query, ?string $sortBy, string $orderBy): Relation
    {
        if (empty($sortBy)) {
            return $query->orderBy('id', 'desc');
        }

        $sortableColumns = [
            'id'             => 'orders.id',
            'total_amount'   => 'orders.total_amount',
            'currency'       => 'orders.currency',
            'date'           => 'orders.order_date',
        ];

        if (isset($sortableColumns[$sortBy])) {
            return $query->orderBy($sortableColumns[$sortBy], $orderBy);
        }

        switch ($sortBy) {
            case 'client_full_name':
                return $query->join('clients', 'orders.client_id', '=', 'clients.id')
                    ->orderBy('clients.name', $orderBy)
                    ->select('orders.*');
            case 'identification':
                return $query->join('clients', 'orders.client_id', '=', 'clients.id')
                    ->orderBy('clients.identification', $orderBy)
                    ->select('orders.*');

            default:
                return $query->orderBy('orders.id', 'desc');
        }
    }

    public function getFilteredQueryOrder(Request $request): Relation
    {

        $cashClosing = $this->getBaseQueryOrder();
        if (is_null($cashClosing)) {
            throw new ModelNotFoundException('No hay un cierre de caja abierto para este vendedor.');
        }
        $ordersQuery = $cashClosing->orders()->with('client');
        $ordersQuery->where('orders.status', Order::COMPLETED);
        $ordersQuery = $this->applyOrderSorting(
            $ordersQuery,
            $request->input('sortBy'),
            $request->input('orderBy', 'desc')
        );
        return $ordersQuery;
    }


    /**
     * Obtiene los recaudos de terceros registrados en la caja abierta del vendedor actual.
     */
    public function getThirdPartyCollectionsQuery(): ?Builder
    {
        $cashClosing = $this->getBaseQueryOrder();
        if (is_null($cashClosing)) {
            return null;
        }

        return CashThirdPartyCollection::query()
            ->where('cash_closing_id', $cashClosing->id)
            ->with('user:id,username')
            ->orderByDesc('id');
    }

    private function getBaseQueryDaily(): Builder
    {
        $query = DailyCashClosure::query()->with([
            'cashClosings.seller',
            'cashClosings.orders' => function ($q) {
                $q->where('status', 'Completed');
            },
        ]);
        if (Auth::check() && Auth::user()->role_id === 2) {
            $latestIds = DailyCashClosure::orderByDesc('id')->limit(10)->pluck('id');
            $query->whereIn('id', $latestIds);
        }
        return $query;
    }

    private function applySortingDaily(Builder $query, ?string $sortBy, string $orderBy): Builder
    {
        if (empty($sortBy)) {
            return $query->orderBy('id', 'desc');
        }

        switch ($sortBy) {
            case 'id':
                return $query->orderBy('id', $orderBy);

            case 'date':
                return $query->orderBy('created_at', $orderBy);

            case 'total_usd':
                return $query->orderBy('total_usd', $orderBy);

            case 'total_cop':
                return $query->orderBy('total_cop', $orderBy);

            case 'total_bs':
                return $query->orderBy('total_bs', $orderBy);

            case 'usd_delivered':
                return $query->orderBy('usd_delivered', $orderBy);

            case 'cop_delivered':
                return $query->orderBy('cop_delivered', $orderBy);

            case 'bs_mobile':
                return $query->orderBy('bs_mobile', $orderBy);

            case 'bs_card': 
                return $query->orderBy('bs_card', $orderBy);

            default:
                return $query->orderBy('id', 'desc');
        }
    }

    public function getFilteredQueryDaily(Request $request): Builder
    {
        $query = $this->getBaseQueryDaily();
        $query = $this->applySortingDaily(
            $query,
            $request->input('sortBy'),
            $request->input('orderBy', 'desc')
        );
        return $query;
    }


    private function getBaseQueryMonthly(): Builder
    {
        return DailyCashClosure::query();
    }

    private function applySortingMonthly(Builder $query, ?string $sortBy, string $orderBy): Builder
    {
        if (empty($sortBy)) {
            return $query->orderByDesc('year')->orderByDesc('month');
        }

        switch ($sortBy) {
            case 'closing_date':
                return $query->orderBy('year', $orderBy)->orderBy('month', $orderBy);
            case 'amount_usd':
                return $query->orderBy('amount_usd_month', $orderBy);
            case 'amount_cop':
                return $query->orderBy('amount_cop_month', $orderBy);
            case 'amount_bs':
                return $query->orderBy('amount_bs_month', $orderBy);
            case 'daily_average':
                return $query->orderBy('total_sales_month', $orderBy);
        }

        return $query;
    }
    public function getFilteredQueryMonthly(Request $request): Collection
    {
        // Obtener tasas de cambio para conversión correcta a USD
        $rates = DB::table('exchange_rates')->pluck('rate', 'currency_code');
        $copRate = (float)($rates['COP'] ?? 1);
        $bsRate  = (float)($rates['EUR'] ?? 1); // BS usa tasa EUR

        $query = $this->getBaseQueryMonthly();

        $query->select(
            DB::raw('YEAR(created_at) as year'),
            DB::raw('MONTH(created_at) as month'),
            DB::raw('COUNT(id) as days_closed'),
            DB::raw('GROUP_CONCAT(id) as daily_closure_ids'),
            DB::raw('SUM(total_sales) as total_sales_month'),
            DB::raw('SUM(total_usd) as amount_usd_month'),
            DB::raw('SUM(total_bs) as amount_bs_month'),
            DB::raw('SUM(total_cop) as amount_cop_month'),
            DB::raw('SUM(total_credits) as amount_credits_month'),
            DB::raw('SUM(usd_cash) as usd_cash'),
            DB::raw('SUM(usd_transfer) as usd_transfer'),
            DB::raw('SUM(usd_paypal) as usd_paypal'),
            DB::raw('SUM(usd_binance) as usd_binance'),
            DB::raw('SUM(total_credits) as usd_credit'),
            DB::raw('SUM(cop_cash) as cop_cash'),
            DB::raw('SUM(cop_transfer) as cop_transfer'),
            DB::raw('SUM(bs_cash) as bs_cash'),
            DB::raw('SUM(bs_mobile) as bs_mobile'),
            DB::raw('SUM(bs_biopago) as bs_biopago'),
            DB::raw('SUM(bs_transfer) as bs_transfer'),
            DB::raw('SUM(bs_card_debito) as bs_card_debito'),
            DB::raw('SUM(bs_card_credit) as bs_card_credit'),
            DB::raw('SUM(cop_spare) as cop_spare')
        )
            ->groupBy('year', 'month');

        $query = $this->applySortingMonthly(
            $query,
            $request->input('sortBy'),
            $request->input('orderBy', 'desc')
        );

        $summaries = $query->get();
        $data = new Collection();
        foreach ($summaries as $summary) {

            $endDate = Carbon::create($summary->year, $summary->month)->endOfMonth();
            $monthName = $endDate->monthName;

            $usd   = (float) $summary->amount_usd_month;
            $bsMethods = (float) $summary->bs_cash
                + (float) $summary->bs_mobile
                + (float) $summary->bs_biopago
                + (float) $summary->bs_transfer
                + (float) $summary->bs_card_debito
                + (float) $summary->bs_card_credit;
            $bs    = $bsMethods > 0 ? $bsMethods : (float) $summary->amount_bs_month;
            $cop   = (float) $summary->amount_cop_month;

            // Usamos directamente la suma acumulada de ventas históricas (USD)
            $totalUsdEquivalent = (float) $summary->total_sales_month;

            $daysClosed = $summary->days_closed;
            $dailyAverageRaw = ($daysClosed > 0) ? ((float)$summary->total_sales_month / $daysClosed) : 0;
            $dailyClosureIds = array_map('intval', explode(',', $summary->daily_closure_ids));

            $credits = (float) $summary->amount_credits_month;

            $object = new \stdClass();
            $object->closing_date  = $endDate->format('Y-m-d');
            $object->created_at    = $endDate->format('Y-m-d');
            $object->period        = ucfirst($monthName) . ' ' . $summary->year;

            $object->amount_usd    = number_format($usd,  2, ',', '.');
            $object->amount_bs     = number_format($bs,   2, ',', '.');
            $object->amount_cop    = number_format($cop,   0, ',', '.');
            $object->amount_credits = number_format($credits, 2, ',', '.');

            // Métodos crudos agregados para popover
            $object->usd_cash = (float)$summary->usd_cash;
            $object->usd_transfer = (float)$summary->usd_transfer;
            $object->usd_paypal = (float)$summary->usd_paypal;
            $object->usd_binance = (float)$summary->usd_binance;
            $object->usd_credit = (float)$summary->usd_credit;
            $object->cop_cash = (float)$summary->cop_cash;
            $object->cop_transfer = (float)$summary->cop_transfer;
            $object->cop_spare = (float)$summary->cop_spare;
            $object->bs_cash = (float)$summary->bs_cash;
            $object->bs_mobile = (float)$summary->bs_mobile;
            $object->bs_biopago = (float)$summary->bs_biopago;
            $object->bs_transfer = (float)$summary->bs_transfer;
            $object->bs_card_debito = (float)$summary->bs_card_debito;
            $object->bs_card_credit = (float)$summary->bs_card_credit;

            // Total unificado en USD equivalente (suma correcta)
            $object->total_usd_equivalent = number_format($totalUsdEquivalent, 2, ',', '.');
            
            // Conversiones equivalentes en USD calculados usando tasa histórica de la fila
            $object->total_bs_in_usd = number_format(($bsRate > 0) ? ($bs / $bsRate) : 0, 2, ',', '.');
            $object->total_cop_in_usd = number_format(($copRate > 0) ? ($cop / $copRate) : 0, 2, ',', '.');

            $object->days_closed       = $daysClosed;
            $object->daily_average_raw = $dailyAverageRaw;
            $object->daily_average     = number_format($dailyAverageRaw, 2, ',', '.');
            $object->daily_closure_ids = $dailyClosureIds;

            $data->push($object);
        }
        return $data;
    }


    private function getBaseQuerySellerCash(): Builder
    {
        return CashClosing::query()->with(['seller']);
    }

    private function applyFilters(Builder $query, array $filters): Builder
    {

        if (!empty($filters['q'])) {
            $sellerIdParam = $filters['q'];
            $query->where('seller_id', $sellerIdParam);
        }

        if (!empty($filters['start_date']) || !empty($filters['end_date'])) {
            $startDate = !empty($filters['start_date']) ? Carbon::parse($filters['start_date'])->startOfDay() : null;
            $endDate = !empty($filters['end_date']) ? Carbon::parse($filters['end_date'])->endOfDay() : null;

            if ($startDate && $endDate) {
                $query->whereBetween('closing_date', [$startDate, $endDate]);
            } elseif ($startDate) {
                $query->where('closing_date', '>=', $startDate);
            } elseif ($endDate) {
                $query->where('closing_date', '<=', $endDate);
            }
        } else {
            $todayStart = Carbon::today()->startOfDay();
            $todayEnd = Carbon::today()->endOfDay();
            $query->whereBetween('closing_date', [$todayStart, $todayEnd]);
        }

        return $query;
    }

    private function applySortingSellerCash(Builder $query, ?string $sortBy, string $orderBy): Builder
    {
        if (empty($sortBy)) {
            return $query->orderBy('id', 'desc');
        }

        switch ($sortBy) {
            case 'total_sales':
                return $query->orderBy('total_sales', $orderBy);
            case 'total_usd':
                return $query->orderBy('total_usd', $orderBy);
            case 'total_cop':
                return $query->orderBy('total_cop', $orderBy);
            case 'total_bs':
                return $query->orderBy('total_bs', $orderBy);
            case 'status':
                return $query->orderBy('status', $orderBy);
        }

        return $query;
    }

    public function getFilteredQuerySellerCash(Request $request): Builder
    {
        $query = $this->getBaseQuerySellerCash();
        $query->where(function ($q) {
            $q->where('total_sales', '>', 0)
              ->orWhere('usd_delivered', '>', 0)
              ->orWhere('cop_delivered', '>', 0)
              ->orWhere('bs_delivered', '>', 0)
              ->orWhere('usd_cash_payment_credit', '>', 0)
              ->orWhere('usd_transfer_payment_credit', '>', 0)
              ->orWhere('cop_cash_payment_credit', '>', 0)
              ->orWhere('bs_cash_payment_credit', '>', 0)
              ->orWhere('total_usd', '>', 0)
              ->orWhere('total_cop', '>', 0)
              ->orWhere('total_bs', '>', 0);
        });
        $filters = [
            'q' => $request->q,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
        ];
        $this->applyFilters($query, $filters);
        $this->applySortingSellerCash($query, $request->input('sortBy'), $request->input('orderBy', 'asc'));
        return $query;
    }

    public function getSellersWithClosures(): Collection
    {
        return DB::table('cash_closing')
            ->join('users', 'cash_closing.seller_id', '=', 'users.id')
            ->join('employees', 'users.id', '=', 'employees.user_id')
            ->where('users.is_active', true) 
            ->where('employees.is_active', true) // Asegurar que el empleado esté activo
            ->select('users.id', 'users.username')
            ->distinct()
            ->orderBy('users.username', 'asc')
            ->get();
    }
}

