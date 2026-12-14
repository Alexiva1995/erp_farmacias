<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $reportTitle ?? 'Reporte de Lotes' }}</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9px;
            color: #222;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #d0d7de;
            padding: 4px 5px;
            text-align: left;
            vertical-align: top;
        }
        th {
            background-color: #f3f4f6;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 8px;
        }
        .text-right { text-align: right; }
        .text-bold { font-weight: bold; }
        .text-uppercase { text-transform: uppercase; }
        .text-primary { color: #2979FF; }
        .text-error { color: #ea5455; }
        .text-warning { color: #d97706; }
        .text-muted { color: #666; }
        .title-container {
            margin-bottom: 14px;
            border-bottom: 2px solid #2979FF;
            padding-bottom: 8px;
        }
        .footer-note {
            margin-top: 10px;
            padding: 6px 8px;
            background-color: #fff8e1;
            border: 1px solid #fde68a;
            color: #92400e;
            font-size: 8.5px;
        }
    </style>
</head>
<body>
    @php
        $today = now()->startOfDay();
        $warningLimit = $today->copy()->addDays(90);

        $formatQty = function ($quantity) use ($isRestaurant) {
            $num = (float) ($quantity ?? 0);
            $decimals = $isRestaurant ? 3 : 2;
            $rounded = round($num, $decimals);
            if (fmod($rounded, 1.0) === 0.0) {
                return number_format($rounded, 0, '.', ',');
            }

            return rtrim(rtrim(number_format($rounded, $decimals, '.', ','), '0'), '.');
        };

        $resolveVariant = function ($lot) {
            $variant = $lot->variant ?? null;
            if (!$variant) {
                return '—';
            }
            $type = trim((string) ($variant->attribute_type ?? ''));
            $value = trim((string) ($variant->attribute_value ?? ''));
            if ($type !== '' && $value !== '') {
                return "{$type}: {$value}";
            }
            if ($value !== '') {
                return $value;
            }

            return $variant->sku ?: ('Variante #' . $variant->id);
        };

        $resolveStatus = function ($lot) use ($today) {
            $status = $lot->status ?: 'available';
            $isPastDue = $status === 'available'
                && $lot->expiration_date
                && $lot->expiration_date->copy()->startOfDay()->lt($today);

            return match (true) {
                $isPastDue => ['label' => 'Vencido (Fecha superada)', 'class' => 'text-error'],
                $status === 'quarantine' => ['label' => 'Cuarentena', 'class' => 'text-warning'],
                $status === 'recalled' => ['label' => 'Retirado', 'class' => 'text-error'],
                $status === 'expired' => ['label' => 'Vencido', 'class' => 'text-error'],
                default => ['label' => 'Disponible', 'class' => ''],
            };
        };
    @endphp

    <div class="title-container">
        @if(!empty($global_logo_base64))
            <img src="{{ $global_logo_base64 }}" style="max-height: 40px; float: right;" alt="Logo">
        @elseif(!empty($global_logo_path) && file_exists($global_logo_path))
            <img src="{{ $global_logo_path }}" style="max-height: 40px; float: right;" alt="Logo">
        @endif
        <div style="font-size: 13px; font-weight: bold; color: #333;">{{ $global_company_name ?? $companyFallback ?? 'Tova ERP' }}</div>
        @if(!empty($global_company_rif))
            <div style="font-size: 9px; color: #666;">RIF: {{ $global_company_rif }}</div>
        @endif
        <h2 class="text-primary" style="margin: 4px 0 0 0; font-size: 13px;">{{ $reportTitle ?? 'Reporte de Lotes' }}</h2>
        <div style="font-size: 9px; color: #666; margin-top: 2px;">
            Generado el: {{ now()->format('d/m/Y h:i A') }} |
            Total mostrados: {{ count($lots) }}
        </div>
        <div style="clear: both;"></div>
    </div>

    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Producto</th>
                <th>{{ $labLabel ?? 'Laboratorio' }}</th>
                @if($showVariant ?? false)
                    <th>Variante</th>
                @endif
                <th>No. Lote</th>
                @if($showLocation ?? true)
                    <th>Ubicación</th>
                @endif
                @if($showExpiration ?? true)
                    <th>Vencimiento</th>
                @endif
                <th>Estado</th>
                <th>Motivo</th>
                <th>Proveedor</th>
                <th class="text-right">Stock Lote</th>
                @if($canViewCost ?? false)
                    <th class="text-right">Costo Unit.</th>
                    <th class="text-right">Valor Total</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse($lots as $lot)
                @php
                    $statusInfo = $resolveStatus($lot);
                    $expClass = 'text-muted';
                    if ($lot->expiration_date) {
                        $expDay = $lot->expiration_date->copy()->startOfDay();
                        if ($expDay->lt($today)) {
                            $expClass = 'text-error text-bold';
                        } elseif ($expDay->lte($warningLimit)) {
                            $expClass = 'text-warning text-bold';
                        } else {
                            $expClass = '';
                        }
                    }
                    $unitCost = $lot->unit_cost !== null ? (float) $lot->unit_cost : 0.0;
                    $totalValue = ((float) ($lot->quantity ?? 0)) * $unitCost;
                @endphp
                <tr>
                    <td class="text-bold">{{ $lot->product?->id ?? $lot->product_id ?? '—' }}</td>
                    <td>
                        <div class="text-bold text-uppercase">{{ $lot->product?->name ?? '—' }}</div>
                        @if(!empty($lot->product?->active_ingredient))
                            <div style="font-size: 7.5px; color: #666;">{{ $lot->product->active_ingredient }}</div>
                        @endif
                    </td>
                    <td class="text-uppercase">{{ $lot->product?->laboratory?->name ?? '—' }}</td>
                    @if($showVariant ?? false)
                        <td>{{ $resolveVariant($lot) }}</td>
                    @endif
                    <td class="text-bold">{{ $lot->lot_number ?: '—' }}</td>
                    @if($showLocation ?? true)
                        <td>{{ $lot->location ?: 'Sin ubicación' }}</td>
                    @endif
                    @if($showExpiration ?? true)
                        <td class="{{ $expClass }}">{{ $lot->expiration_date?->format('d/m/Y') ?? 'Sin vencimiento' }}</td>
                    @endif
                    <td class="text-bold {{ $statusInfo['class'] }}">{{ $statusInfo['label'] }}</td>
                    <td>{{ $lot->status_reason ?: '—' }}</td>
                    <td>{{ $lot->supplier?->name ?? '—' }}</td>
                    <td class="text-right text-bold">{{ $formatQty($lot->quantity) }}</td>
                    @if($canViewCost ?? false)
                        <td class="text-right">{{ number_format($unitCost, 2, '.', ',') }}</td>
                        <td class="text-right text-bold">{{ number_format($totalValue, 2, '.', ',') }}</td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="13" style="text-align: center; padding: 14px; color: #666;">
                        No se encontraron lotes para exportar con los filtros seleccionados.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>

    @if(!empty($reachedPdfLimit))
        <div class="footer-note">
            Aviso: Se alcanzó el límite máximo de {{ number_format($pdfLimit ?? 2000, 0, '.', ',') }} filas para exportación en PDF. Para obtener el listado completo sin truncar, utiliza la exportación a Excel (.xlsx).
        </div>
    @endif
</body>
</html>
