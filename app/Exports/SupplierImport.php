<?php

namespace App\Exports;

use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithBatchInserts;
use Maatwebsite\Excel\Concerns\WithCalculatedFormulas;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStartRow;
use Illuminate\Support\Facades\Log;

class SupplierImport implements ToCollection, WithStartRow, WithCalculatedFormulas, WithChunkReading, WithBatchInserts, WithMultipleSheets
{
    private Collection $cleanedRows;

    public function sheets(): array
    {
        return [
            0 => $this,
        ];
    }

    public function __construct(
        private readonly int $supplierId,
        private readonly int $startRow,
        private readonly ?string $codSupplierCol,
        private readonly string $nameCol,
        private readonly ?string $barcodeCol,
        private readonly ?string $qtyCol,
        private readonly ?float $currencyCol,
        private readonly ?string $costBsCol,
        private readonly ?string $costUsdCol,
        private readonly ?string $activeIngredientCol,
        private readonly ?string $expirationCol,
        private readonly ?string $laboratoryCol = null,
        private readonly ?string $creditDaysCol = null,
        private readonly ?int $defaultCreditDays = null,
        private readonly ?string $cost2Col = null,
    ) {
        $this->cleanedRows = collect();
    }

    public function startRow(): int
    {
        return $this->startRow;
    }

    public function chunkSize(): int
    {
        return 500;
    }

    public function batchSize(): int
    {
        return 500;
    }

    public function collection(Collection $rows)
    {
        if (
            $this->supplierId === "null" ||
            $this->startRow === "null" ||
            $this->nameCol === "null"
        ) {
            throw new \Exception("Los campos fila de inicio y nombre no se encuentran definidos");
        }

        $now = now();
        $currency = $this->currencyCol ?? 1;
        $supplier = Supplier::select(['id', 'comparator_discount_mode', 'comparator_discount_percentage'])
            ->find($this->supplierId);
        $comparatorMode = $supplier?->comparator_discount_mode ?? 'original';
        $comparatorPct = (float) ($supplier?->comparator_discount_percentage ?? 0);

        $toNumber = function (string|null $value): ?float {
            if ($value === null || $value === '') {
                return null;
            }

            // 1. Quitar todo lo que no sea dígito, coma, punto o signo menos
            $clean = preg_replace('/[^\d,.\-]/', '', (string) $value);

            // 2. Si empieza por puntos o comas (sobras de prefijos como Bs.F.), quitarlos del inicio
            $clean = ltrim($clean, '.,');

            // 3. Identificar cuál es el separador decimal
            $lastComma = strrpos($clean, ',');
            $lastDot = strrpos($clean, '.');

            if ($lastComma !== false && $lastDot !== false) {
                if ($lastComma > $lastDot) {
                    // Coma es decimal (ej: 1.234,56)
                    $clean = str_replace('.', '', $clean);
                    $clean = str_replace(',', '.', $clean);
                } else {
                    // Punto es decimal (ej: 1,234.56)
                    $clean = str_replace(',', '', $clean);
                }
            } elseif ($lastComma !== false) {
                // Solo hay coma. Si hay más de una, es separador de miles.
                if (substr_count($clean, ',') > 1) {
                    $clean = str_replace(',', '', $clean);
                } else {
                    // Una sola coma: asumimos decimal
                    $clean = str_replace(',', '.', $clean);
                }
            } elseif ($lastDot !== false) {
                // Solo hay punto. Si hay más de uno, es separador de miles.
                if (substr_count($clean, '.') > 1) {
                    $clean = str_replace('.', '', $clean);
                }
            }

            $float = (float) $clean;
            return is_finite($float) ? $float : null;
        };

        $barcodes = $rows
            ->map(fn($row) => $row[$this->colIndex($this->barcodeCol)] ?? null)
            ->filter()
            ->map(fn($b) => trim((string) $b))
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        $products = Product::with('laboratory')
            ->whereIn('barcode', $barcodes)
            ->get()
            ->keyBy('barcode');

        $processedChunk = $rows
            ->filter(function ($row) {
                $cod = trim((string) ($row[$this->colIndex($this->codSupplierCol)] ?? ""));
                $name = trim((string) ($row[$this->colIndex($this->nameCol)] ?? ""));

                return !empty(array_filter((array) $row))
                    && $name !== ''
                    && $name !== 'DESCRIPCIÓN'
                    && $cod !== 'LISTADO GENERAL'
                    && $cod !== 'CODIGO';
            })
            ->map(function ($row) use ($now, $currency, $toNumber, $products, $comparatorMode, $comparatorPct) {
                $cod = trim((string) ($row[$this->colIndex($this->codSupplierCol)] ?? ""));
                $name = trim((string) ($row[$this->colIndex($this->nameCol)] ?? ""));
                $active_ingredient = trim((string) ($row[$this->colIndex($this->activeIngredientCol)] ?? ""));
                $bar = trim((string) ($row[$this->colIndex($this->barcodeCol)] ?? ""));

                $cost1Raw = $this->costUsdCol !== null
                    ? $row[$this->colIndex($this->costUsdCol)] ?? null
                    : null;
                $cost1 = $cost1Raw !== null ? $toNumber((string) $cost1Raw) : null;

                // Si no viene Costo 1 en USD, usar Costo en Bs dividido por la tasa (solo si no existe columna USD)
                if (($cost1 === null || $cost1 <= 0) && $this->costUsdCol === null && $this->costBsCol !== null) {
                    $costBsRaw = $row[$this->colIndex($this->costBsCol)] ?? null;
                    $costBs = $costBsRaw !== null ? $toNumber((string) $costBsRaw) : null;
                    if ($costBs !== null && $costBs > 0) {
                        $cost1 = $currency > 1 ? round($costBs / $currency, 2) : $costBs;
                    }
                }

                // Costo 2 es exclusivo para precio con descuento o columna explícita de Costo 2 en Excel
                $cost2Raw = $this->cost2Col !== null
                    ? $row[$this->colIndex($this->cost2Col)] ?? null
                    : null;
                $cost2 = $cost2Raw !== null ? $toNumber((string) $cost2Raw) : null;

                // Fallback: si no tiene Costo 2 o viene vacío/0, toma Costo 1. Si solo viene Costo 2, toma Costo 2.
                if (($cost2 === null || $cost2 <= 0) && ($cost1 !== null && $cost1 > 0)) {
                    $cost2 = $cost1;
                } elseif (($cost1 === null || $cost1 <= 0) && ($cost2 !== null && $cost2 > 0)) {
                    $cost1 = $cost2;
                }

                // Aplicar modo de descuento configurado en el proveedor
                if ($comparatorMode === 'apply_discount' && $comparatorPct > 0 && $cost1 !== null && $cost1 > 0) {
                    $cost2 = round($cost1 * max(0, 1 - ($comparatorPct / 100)), 2);
                } elseif ($comparatorMode === 'none' && $cost1 !== null && $cost1 > 0) {
                    $cost2 = $cost1;
                }

                $cod = $cod === "" ? null : $cod;
                $name = $name === "" ? null : $name;
                $bar = $bar === "" ? null : $bar;
                $cost1 = $cost1 ?? 0.0;
                $cost2 = $cost2 ?? 0.0;

                if ($name === null) {
                    return null;
                }

                $expiration = $this->parseExpirationDate($row[$this->colIndex($this->expirationCol)] ?? null);

                $creditDays = null;
                if (!empty($this->creditDaysCol)) {
                    $rawCredit = $row[$this->colIndex($this->creditDaysCol)] ?? null;
                    $creditDays = $this->parseCreditDays($rawCredit);
                }
                if ($creditDays === null && $this->defaultCreditDays !== null) {
                    $creditDays = $this->defaultCreditDays;
                }

                $data = [
                    "cod_supplier" => $cod,
                    "name" => $this->cleanCell($name),
                    "barcode_match" => $bar,
                    "quantity" => $row[$this->colIndex($this->qtyCol)] ?? null,
                    "unit_cost" => $this->castToFloat($cost1),
                    "unit_cost_usd" => $this->castToFloat($cost1),
                    "expiration" => $expiration,
                    "credit_days" => $creditDays,
                    "supplier_id" => $this->supplierId,
                    "created_at" => $now,
                    "updated_at" => $now,
                    "connection_date" => $now,
                    'active_ingredient' => $this->cleanCell($active_ingredient),
                    "laboratory" => !empty($this->laboratoryCol) ? $this->cleanCell($row[$this->colIndex($this->laboratoryCol)] ?? null) : null,
                    "product_id" => null,
                    "unit_cost_with_discount" => $this->castToFloat($cost2),
                    "unit_cost_usd_with_discount" => $this->castToFloat($cost2),
                ];

                $product = $products->get($bar);
                if ($product) {
                    $data['laboratory'] = $data['laboratory'] ?: $product->laboratory?->name;
                    $data['product_id'] = $product->id;
                }

                return $data;
            })
            ->filter();

        $this->cleanedRows = $this->cleanedRows->concat($processedChunk);
    }

    public function getRows(): Collection
    {
        return $this->cleanedRows;
    }

    private function colIndex(?string $letters): ?int
    {
        if (!$letters) {
            return null;
        }
        $letters = trim($letters);
        if (is_numeric($letters)) {
            return (int) $letters - 1;
        }
        $letters = strtoupper($letters);
        $len = strlen($letters);
        $index = 0;
        for ($i = 0; $i < $len; $i++) {
            $index = $index * 26 + (ord($letters[$i]) - 64);
        }
        return $index - 1;
    }

    private function cleanCell(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = mb_convert_encoding($value, "UTF-8", "UTF-8");
        $value = preg_replace("/\p{Z}+/u", " ", $value);
        $value = preg_replace("/\s+/u", " ", $value);
        return trim($value);
    }

    private function castToFloat(?float $value): string
    {
        if (is_null($value)) {
            return "0.00";
        }
        return number_format((float) $value, 2, ".", "");
    }

    public static function parseCreditDays(mixed $rawValue): ?int
    {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        $str = strtoupper(trim((string) $rawValue));
        if ($str === '') {
            return null;
        }

        if (str_contains($str, 'CONTADO') || str_contains($str, 'PREPAGO')) {
            return 0;
        }

        if (is_numeric($str)) {
            $val = (int) round((float) $str);
            return $val >= 0 ? $val : null;
        }

        if (preg_match('/(\d+)/', $str, $matches)) {
            $val = (int) $matches[1];
            return $val >= 0 ? $val : null;
        }

        return null;
    }

    /**
     * Convierte fechas de vencimiento en múltiples formatos (serial Excel, Y-m-d, d/m/Y, etc.) a Y-m-d.
     */
    private function parseExpirationDate(mixed $rawValue): ?string
    {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        if ($rawValue instanceof \DateTimeInterface) {
            return $rawValue->format('Y-m-d');
        }

        if (is_numeric($rawValue)) {
            $num = (float) $rawValue;
            if ($num >= 20000 && $num <= 100000) {
                try {
                    return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($num)->format('Y-m-d');
                } catch (\Throwable) {
                    return null;
                }
            }
            return null;
        }

        $str = trim((string) $rawValue);
        if ($str === '') {
            return null;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'm/d/Y', 'Y-m-d H:i:s', 'd/m/Y H:i:s'] as $format) {
            $dt = \DateTime::createFromFormat($format, $str);
            if ($dt instanceof \DateTimeInterface) {
                return $dt->format('Y-m-d');
            }
        }

        try {
            return \Carbon\Carbon::parse($str)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
