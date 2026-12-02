<?php

namespace App\Data;

use Spatie\LaravelData\Data;


class ProfitabilityEditData extends Data
{

    public function __construct(
        public int $id,
        public int $product_id,
        public float $profitability_percentage,
        public int $is_locked,
        public ?float $shipping_cost = null,
        public ?float $packaging_cost = null,
        public ?float $expense_margin = null,
        public ?float $profit_margin = null,
        public ?float $tax_usa = null,
        public ?float $designated_price = null,
        public ?float $designated_price_cop = null,
        public ?bool $use_designated_price = null,
    ) {}
}
