<?php

declare(strict_types=1);

namespace App\Services\Quotation;

use App\Enums\QuotationStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\CashClosing;
use App\Models\Client;
use App\Models\Order;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationProduct;
use App\Services\Order\OrderActionService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class QuotationActionService
{
    public function __construct()
    {
    }

    public function loadProductDetails(Product $product): Product
    {
        $product->load([
            'laboratory',
            'individualOffers',
            'category.offers',
        ]);

        // Calcular valid_stock_sum (stock válido: lotes no expirados o sin fecha de vencimiento con cantidad > 0)
        $validStockSum = $product->lots()
            ->where('quantity', '>', 0)
            ->where(function ($query) {
                $query->whereNull('expiration_date')
                    ->orWhere('expiration_date', '>=', now());
            })
            ->sum('quantity');

        // Agregar valid_stock_sum como atributo al producto para asegurar que se incluya en JSON
        $product->setAttribute('valid_stock_sum', $validStockSum ?? 0);

        // Asegurar que los accesores estén disponibles en la serialización
        $product->append(['price_bs', 'price_cop', 'discount_percentage', 'discount_type', 'discount_source_id']);

        return $product;
    }

    public function createQuotation(array $validatedData): Quotation
    {
        DB::beginTransaction();
        try {
            $quotationProductsData = [];
            $now = now();
            $taxExemptValue = ($validatedData['total_iva_usd'] > 0) ? 1 : 0;

            // Validar stock disponible de los productos (excluyendo platillos sin product_id)
            $this->validateProductsStock($validatedData['products']);

            $quotationId = !empty($validatedData['quotation_id']) ? (int) $validatedData['quotation_id'] : null;
            $payload = [
                'currency' => Quotation::normalizeCurrencyForDb($validatedData['currency'] ?? 'USD'),
                'tax_exempt' => $taxExemptValue,
                'vat' => $validatedData['total_iva_usd'],
                'total' => $validatedData['grand_total_usd'],
                'created_by' => Auth::id(),
                'client_id' => empty($validatedData['client_id']) ? null : $validatedData['client_id'],
                'notes' => $validatedData['notes'] ?? null,
            ];

            $requestedStatus = $validatedData['status'] ?? null;

            // Si ya se reservó o se está editando una cotización existente, actualizar la misma fila
            if ($quotationId !== null) {
                $quotation = Quotation::lockForUpdate()->findOrFail($quotationId);
                $currentStatus = $quotation->status instanceof QuotationStatus
                    ? $quotation->status
                    : QuotationStatus::tryFrom((string) ($quotation->status ?? 'open'));

                if ($currentStatus === QuotationStatus::COMPLETED) {
                    throw new ConflictHttpException('Esta cotización ya fue cobrada y no puede modificarse. Cree un complemento.');
                }

                // Al finalizar un borrador (o guardar explícitamente como open), marcar como lista para caja
                if ($requestedStatus === QuotationStatus::OPEN->value && $currentStatus === QuotationStatus::DRAFT) {
                    $payload['status'] = QuotationStatus::OPEN->value;
                }

                // No sobreescribir el creador original al editar una precotización existente
                unset($payload['created_by']);
                $quotation->update($payload);
                QuotationProduct::where('quotation_id', $quotation->id)->delete();
            } else {
                $payload['status'] = $requestedStatus === QuotationStatus::DRAFT->value
                    ? QuotationStatus::DRAFT->value
                    : QuotationStatus::OPEN->value;
                $quotation = Quotation::create($payload);
            }

            foreach ($validatedData['products'] as $itemData) {
                $quotationProductsData[] = [
                    'quotation_id' => $quotation->id,
                    'product_id' => $itemData['id'] ?? null,
                    'dish_id' => $itemData['dish_id'] ?? null,
                    'units' => $itemData['quantity'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if (!empty($quotationProductsData)) {
                QuotationProduct::insert($quotationProductsData);
            }
            DB::commit();
            $quotation->load(['client', 'creator', 'lockedBy', 'products.product', 'products.dish']);
            return $quotation;
        } catch (InsufficientStockException|\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error creating quotation: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            throw $e;
        }
    }

    /**
     * Valida que cada producto agregado a la cotización tenga stock válido suficiente.
     *
     * @param array<int, array<string, mixed>> $productsData
     * @throws InsufficientStockException
     */
    private function validateProductsStock(array $productsData): void
    {
        $requestedByProduct = [];
        foreach ($productsData as $itemData) {
            $productId = isset($itemData['id']) ? (int) $itemData['id'] : 0;
            if ($productId <= 0) {
                continue;
            }
            $requestedByProduct[$productId] = ($requestedByProduct[$productId] ?? 0) + (int) ($itemData['quantity'] ?? 0);
        }

        if (empty($requestedByProduct)) {
            return;
        }

        $products = Product::query()
            ->select(['id', 'name'])
            ->whereIn('id', array_keys($requestedByProduct))
            ->withSum(['lots as valid_stock_sum' => function ($query) {
                $query->where('quantity', '>', 0)
                    ->where(function ($q) {
                        $q->whereNull('expiration_date')
                            ->orWhere('expiration_date', '>=', now());
                    });
            }], 'quantity')
            ->get()
            ->keyBy('id');

        foreach ($requestedByProduct as $productId => $requestedQty) {
            $product = $products->get($productId);
            if (!$product) {
                continue;
            }

            $availableStock = (int) ($product->valid_stock_sum ?? 0);
            if ($availableStock <= 0) {
                throw new InsufficientStockException(
                    $product->name,
                    0,
                    $requestedQty,
                    "El producto \"{$product->name}\" no tiene stock disponible."
                );
            }

            if ($requestedQty > $availableStock) {
                throw new InsufficientStockException(
                    $product->name,
                    $availableStock,
                    $requestedQty,
                    "No hay suficiente stock para \"{$product->name}\". Disponible: {$availableStock}. Solicitado: {$requestedQty}."
                );
            }
        }
    }

    /**
     * Actualiza una precotización existente mientras siga abierta o tomada por el mismo usuario.
     */
    public function updateQuotation(int $quotationId, array $validatedData): Quotation
    {
        $validatedData['quotation_id'] = $quotationId;

        return $this->createQuotation($validatedData);
    }

    /**
     * Lista paginada de precotizaciones del día para la bandeja rápida del TPV.
     */
    public function getTodayQuotations(?string $status = null, ?string $search = null, int $perPage = 20): array
    {
        $todayStart = Carbon::today()->startOfDay();
        $todayEnd = Carbon::today()->endOfDay();

        $baseQuery = Quotation::query()
            ->whereBetween('created_at', [$todayStart, $todayEnd])
            ->where('status', '!=', QuotationStatus::DRAFT->value);

        // Contadores rápidos por estado para los badges del TPV
        $countsRaw = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $counts = [
            'open' => (int) ($countsRaw[QuotationStatus::OPEN->value] ?? 0),
            'in_checkout' => (int) ($countsRaw[QuotationStatus::IN_CHECKOUT->value] ?? 0),
            'completed' => (int) ($countsRaw[QuotationStatus::COMPLETED->value] ?? 0),
            'cancelled' => (int) ($countsRaw[QuotationStatus::CANCELLED->value] ?? 0),
        ];

        $query = (clone $baseQuery)
            ->select([
                'id',
                'currency',
                'tax_exempt',
                'vat',
                'total',
                'status',
                'created_by',
                'client_id',
                'order_id',
                'locked_by',
                'locked_at',
                'completed_at',
                'cancelled_at',
                'parent_quotation_id',
                'notes',
                'created_at',
            ])
            ->with([
                'client:id,name,last_name,identification',
                'creator:id,username',
                'lockedBy:id,username',
            ])
            ->withCount('products')
            ->orderBy('id', 'desc');

        if (!empty($status) && $status !== 'all') {
            $query->where('status', $status);
        }

        if (!empty($search)) {
            $term = trim($search);
            $cleanId = preg_replace('/^(?:#|COT-?)/i', '', $term);
            $query->where(function ($q) use ($term, $cleanId) {
                if ($cleanId !== '' && ctype_digit($cleanId)) {
                    $q->where('id', (int) $cleanId);
                } else {
                    $q->where('id', 'like', "%{$term}%");
                }
                $q->orWhereHas('client', fn ($c) => $c
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%")
                    ->orWhere('identification', 'like', "%{$term}%"))
                    ->orWhereHas('creator', fn ($u) => $u
                        ->where('username', 'like', "%{$term}%"));
            });
        }

        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->paginate(max(1, min($perPage, 100)));

        return [
            'paginator' => $paginator,
            'counts' => $counts,
        ];
    }

    /**
     * Toma una precotización de forma atómica, crea la orden en TPV con su moneda exacta
     * y carga todos sus productos en una sola operación.
     */
    public function startCheckout(int $quotationId, int $cashierId): array
    {
        $orderActionService = app(OrderActionService::class);
        $warnings = [];
        $order = null;
        $quotation = null;
        $orderCurrency = 'USD';

        DB::transaction(function () use ($quotationId, $cashierId, &$order, &$quotation, &$orderCurrency) {
            $quotation = Quotation::with(['products.product', 'products.dish', 'client', 'lockedBy'])
                ->lockForUpdate()
                ->find($quotationId);

            if (!$quotation) {
                throw new NotFoundHttpException('Precotización no encontrada.');
            }

            if ($quotation->products->isEmpty()) {
                throw new ConflictHttpException('La precotización no tiene productos para cobrar.');
            }

            $status = $quotation->status instanceof QuotationStatus
                ? $quotation->status
                : (QuotationStatus::tryFrom((string) ($quotation->status ?? 'open')) ?? QuotationStatus::OPEN);

            $orderCurrency = Quotation::normalizeCurrencyForApi($quotation->currency);

            if ($status === QuotationStatus::DRAFT) {
                throw new ConflictHttpException('Esta precotización aún está en borrador. Finalícela para enviarla a caja.');
            }

            if ($status === QuotationStatus::COMPLETED) {
                throw new ConflictHttpException('Esta precotización ya fue cobrada.');
            }

            if ($status === QuotationStatus::CANCELLED) {
                throw new ConflictHttpException('Esta precotización está anulada. Reábrala primero si desea cobrarla.');
            }

            if ($status === QuotationStatus::IN_CHECKOUT) {
                if ((int) $quotation->locked_by !== $cashierId) {
                    $lockerName = $quotation->lockedBy?->name ?? $quotation->lockedBy?->username ?? 'otro usuario';
                    throw new ConflictHttpException("Esta precotización está siendo atendida por {$lockerName}.");
                }

                // Si ya la tiene tomada este mismo usuario y la orden sigue pendiente, retornarla directamente
                if ($quotation->order_id) {
                    $existingOrder = Order::with(['seller', 'client'])
                        ->where('id', $quotation->order_id)
                        ->where('status', Order::PENDING)
                        ->first();
                    if ($existingOrder) {
                        $order = $existingOrder;
                        return;
                    }
                }
            }

            // Verificar que el cajero no tenga otra orden abierta con productos
            $currentPending = Order::where('seller_id', $cashierId)
                ->where('status', Order::PENDING)
                ->withCount('details')
                ->first();

            if ($currentPending) {
                if ($currentPending->details_count > 0 && (int) $currentPending->quotation_id !== $quotation->id) {
                    throw new ConflictHttpException('Tienes una orden abierta en caja. Finalízala, resérvala o cancélala antes de abrir otra precotización.');
                }
                if ($currentPending->details_count === 0) {
                    $currentPending->delete();
                }
            }

            // Resolver cliente (o Consumidor Final si la cotización no tiene cliente asignado)
            $clientId = $quotation->client_id;
            if (!$clientId) {
                $defaultClient = Client::where('identification', '99999999')->first();
                $clientId = $defaultClient?->id;
            }

            if (!$clientId) {
                throw new ConflictHttpException('No se encontró el cliente por defecto (Consumidor Final) para iniciar la orden.');
            }

            // Asegurar turno de caja abierto para el usuario que cobra
            $openCashClosing = CashClosing::where('seller_id', $cashierId)
                ->where('status', CashClosing::OPEN)
                ->first();

            if (!$openCashClosing) {
                $openCashClosing = CashClosing::create([
                    'seller_id' => $cashierId,
                    'status' => CashClosing::OPEN,
                    'opening_date' => Carbon::now(),
                ]);
            }

            $order = Order::create([
                'client_id' => $clientId,
                'seller_id' => $cashierId,
                'cash_closing_id' => $openCashClosing->id,
                'currency' => $orderCurrency,
                'status' => Order::PENDING,
                'total_amount' => 0,
                'total_amount_usd' => 0,
                'money_returns' => 0,
                'total_cost' => 0,
                'payment_methods' => null,
                'quotation_id' => $quotation->id,
                'quoted_by' => $quotation->created_by,
            ]);

            $quotation->update([
                'status' => QuotationStatus::IN_CHECKOUT->value,
                'locked_by' => $cashierId,
                'locked_at' => now(),
                'order_id' => $order->id,
            ]);
        });

        // Cargar todos los productos/platillos en la orden usando la moneda exacta guardada en la precotización
        $order->loadMissing('details');
        if ($order->details->isEmpty()) {
            $resourceService = app(\App\Services\Resources\ResourceService::class);
            $tasaCop = $orderCurrency === 'COP' ? (float) ($resourceService->getExchangeRate('COP') ?: 1) : 1.0;
            $tasaBs = $orderCurrency === 'BS' ? (float) ($resourceService->getExchangeRate('BS') ?: 1) : 1.0;

            foreach ($quotation->products as $qProduct) {
                try {
                    if ($qProduct->dish_id) {
                        $orderActionService->addUpdateOrderItems($order, [
                            'dish_id' => $qProduct->dish_id,
                            'quantity' => (int) $qProduct->units,
                            'is_direct_add' => true,
                        ]);
                    } elseif ($qProduct->product_id) {
                        $product = $qProduct->product;
                        $priceUsd = (float) ($product?->designated_price ?? $product?->sale_price ?? 0);
                        $priceAtProduct = match ($orderCurrency) {
                            'COP' => ceil(round($priceUsd * $tasaCop) / 100) * 100,
                            'BS' => round($priceUsd * $tasaBs, 2),
                            default => $priceUsd,
                        };

                        $orderActionService->addUpdateOrderItems($order, [
                            'product_id' => $qProduct->product_id,
                            'quantity' => (int) $qProduct->units,
                            'price_usd_unit' => $priceUsd,
                            'price_at_product' => $priceAtProduct,
                            'currency_at_order' => $orderCurrency,
                            'is_direct_add' => true,
                        ]);
                    }
                } catch (\Throwable $e) {
                    $itemName = $qProduct->product?->name ?? $qProduct->dish?->name ?? "ID {$qProduct->product_id}";
                    $warnings[] = "No se pudo agregar \"{$itemName}\": {$e->getMessage()}";
                }
            }
        }

        $order->refresh();
        $order->load(['seller', 'client', 'details.product', 'details.dish']);
        $quotation->refresh();
        $quotation->load(['client', 'creator', 'lockedBy', 'products.product', 'products.dish']);

        return [
            'order' => $order,
            'quotation' => $quotation,
            'currency' => $orderCurrency,
            'warnings' => $warnings,
        ];
    }

    /**
     * Reabre una precotización:
     * - Si estaba en caja (in_checkout): libera el bloqueo, cancela la orden pendiente vinculada y vuelve a open.
     * - Si estaba anulada/vencida: vuelve a open para poder editarse o cobrarse.
     * - Si ya fue cobrada (completed): NO muta la orden/cotización histórica; crea una nueva precotización
     *   complementaria vinculada por parent_quotation_id en la misma moneda y cliente.
     */
    public function reopenQuotation(int $quotationId, int $userId): array
    {
        return DB::transaction(function () use ($quotationId, $userId) {
            $quotation = Quotation::lockForUpdate()->find($quotationId);

            if (!$quotation) {
                throw new NotFoundHttpException('Precotización no encontrada.');
            }

            $status = $quotation->status instanceof QuotationStatus
                ? $quotation->status
                : (QuotationStatus::tryFrom((string) ($quotation->status ?? 'open')) ?? QuotationStatus::OPEN);

            if ($status === QuotationStatus::COMPLETED) {
                $complement = Quotation::create([
                    'currency' => Quotation::normalizeCurrencyForDb($quotation->currency),
                    'tax_exempt' => 0,
                    'vat' => 0,
                    'total' => 0,
                    'status' => QuotationStatus::OPEN->value,
                    'created_by' => $userId,
                    'client_id' => $quotation->client_id,
                    'parent_quotation_id' => $quotation->id,
                    'notes' => "Complemento de precotización #{$quotation->id}",
                ]);
                $complement->load(['client', 'creator', 'lockedBy', 'products.product', 'products.dish']);

                return [
                    'mode' => 'complement_created',
                    'message' => "La precotización #{$quotation->id} ya fue cobrada. Se creó el complemento #{$complement->id}.",
                    'quotation' => $complement,
                ];
            }

            // Si tiene una orden pendiente asociada, cancelarla para liberar stock reservado
            if ($quotation->order_id) {
                $pendingOrder = Order::where('id', $quotation->order_id)
                    ->where('status', Order::PENDING)
                    ->first();
                if ($pendingOrder) {
                    $pendingOrder->status = Order::CANCELLED;
                    $pendingOrder->save();
                }
            }

            $quotation->update([
                'status' => QuotationStatus::OPEN->value,
                'locked_by' => null,
                'locked_at' => null,
                'order_id' => null,
                'cancelled_at' => null,
            ]);

            $quotation->load(['client', 'creator', 'lockedBy', 'products.product', 'products.dish']);

            return [
                'mode' => 'reopened',
                'message' => "Precotización #{$quotation->id} devuelta a abiertas.",
                'quotation' => $quotation,
            ];
        });
    }

    /**
     * Anula una precotización que aún no ha sido cobrada.
     */
    public function cancelQuotation(int $quotationId, int $userId): Quotation
    {
        return DB::transaction(function () use ($quotationId) {
            $quotation = Quotation::lockForUpdate()->find($quotationId);

            if (!$quotation) {
                throw new NotFoundHttpException('Precotización no encontrada.');
            }

            $status = $quotation->status instanceof QuotationStatus
                ? $quotation->status
                : (QuotationStatus::tryFrom((string) ($quotation->status ?? 'open')) ?? QuotationStatus::OPEN);

            if ($status === QuotationStatus::COMPLETED) {
                throw new ConflictHttpException('No se puede anular una precotización ya cobrada.');
            }

            if ($quotation->order_id) {
                $pendingOrder = Order::where('id', $quotation->order_id)
                    ->where('status', Order::PENDING)
                    ->first();
                if ($pendingOrder) {
                    $pendingOrder->status = Order::CANCELLED;
                    $pendingOrder->save();
                }
            }

            $quotation->update([
                'status' => QuotationStatus::CANCELLED->value,
                'locked_by' => null,
                'locked_at' => null,
                'order_id' => null,
                'cancelled_at' => now(),
            ]);

            $quotation->load(['client', 'creator', 'lockedBy', 'products.product', 'products.dish']);

            return $quotation;
        });
    }

    public function getProducts(int|string $quotationId): ?Quotation
    {
        return Quotation::with(['products.product', 'products.dish', 'client', 'creator', 'lockedBy'])->find($quotationId);
    }

    public function getLastNumber(): ?Quotation
    {
        return Quotation::latest('id')->first();
    }
}
