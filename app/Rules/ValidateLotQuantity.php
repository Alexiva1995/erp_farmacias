<?php

namespace App\Rules;

use App\Models\Product;
use App\Models\ProductLot;
use Illuminate\Contracts\Validation\Rule;

class ValidateLotQuantity implements Rule
{
    protected $productId;
    protected $lotId;
    protected $message;

    public function __construct($productId, $lotId = null)
    {
        $this->productId = $productId;
        $this->lotId = $lotId;
    }

    public function passes($attribute, $value)
    {
        if (!is_numeric($value) || (float) $value < 0) {
            $this->message = 'La cantidad debe ser un valor numérico válido mayor o igual a 0.';
            return false;
        }

        $product = Product::find($this->productId);
        if (!$product) {
            $this->message = 'Producto no encontrado.';
            return false;
        }

        // Permitir ingresos válidos aun con discrepancia histórica entre products.stock y product_lots;
        // ProductLotObserver sincroniza products.stock con la suma de lotes al guardar.
        return true;
    }

    public function message()
    {
        return $this->message ?? 'La cantidad del lote no es válida.';
    }
}
