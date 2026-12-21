<?php

declare(strict_types=1);

namespace App\Services\Quotation;

use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationProduct;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;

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

            $quotationId = !empty($validatedData['quotation_id']) ? (int) $validatedData['quotation_id'] : null;
            $payload = [
                'currency' => $validatedData['currency'] ?? null,
                'tax_exempt' => $taxExemptValue,
                'vat' => $validatedData['total_iva_usd'],
                'total' => $validatedData['grand_total_usd'],
                'created_by' => Auth::id(),
                'client_id' => empty($validatedData['client_id']) ? null : $validatedData['client_id'],
            ];

            // Si ya se reservó un número real de cotización al agregar el primer producto, actualizar la misma fila
            if ($quotationId !== null) {
                $quotation = Quotation::findOrFail($quotationId);
                $quotation->update($payload);
                QuotationProduct::where('quotation_id', $quotation->id)->delete();
            } else {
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
            $quotation->load(['products.product', 'products.dish']);
            return $quotation;
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating quotation: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
            throw $e;
        }
    }

    public function getProducts(string $quotationId): ?Quotation
    {
        $quotation = Quotation::with(['products.product', 'products.dish'])->find($quotationId);
        return $quotation;
    }

    public function getLastNumber(): ?Quotation
    {
        $quotation = Quotation::latest('id')->first();
        return $quotation;
    }
}
