<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Reporte de Productos</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 10px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #ccc;
            padding: 5px;
            text-align: left;
        }
        th {
            background-color: #eee;
            font-weight: bold;
        }
        .text-right { text-align: right; }
        .text-bold { font-weight: bold; }
    </style>
</head>
<body>
    <div style="margin-bottom: 20px; border-bottom: 2px solid #2979FF; padding-bottom: 10px;">
        @if(!empty($global_logo_base64))
            <img src="{{ $global_logo_base64 }}" style="max-height: 40px; float: right;" alt="Logo">
        @elseif(!empty($global_logo_path) && file_exists($global_logo_path))
            <img src="{{ $global_logo_path }}" style="max-height: 40px; float: right;" alt="Logo">
        @endif
        <div style="font-size: 13px; font-weight: bold; color: #333;">{{ $global_company_name ?? (!empty($isSaasAdmin) ? 'SAAS / PLANES' : (!empty($isSportsRental) ? 'DEPORTES / BODEGA' : (!empty($isMiniMarket) ? 'MINIMARKET' : (!empty($isRestaurant) ? 'RESTAURANTE' : 'FARMACIA')))) }}</div>
        @if(!empty($global_company_rif))
            <div style="font-size: 9px; color: #666;">RIF: {{ $global_company_rif }}</div>
        @endif
        <h2 style="color: #2979FF; margin: 4px 0 0 0; font-size: 13px;">{{ !empty($isSaasAdmin) ? 'Lista de Planes — SAAS / PLANES' : 'Lista de Productos' }} @if(empty($isSaasAdmin) && !empty($isSportsRental)) — DEPORTES / BODEGA @elseif(empty($isSaasAdmin) && !empty($isMiniMarket)) — MINIMARKET @endif</h2>
        <div style="font-size: 9px; color: #666; margin-top: 2px;">Fecha: {{ now()->format('d/m/Y h:i A') }} | Registros: {{ count($products) }}</div>
        <div style="clear: both;"></div>
    </div>

    <table>
        <thead>
            <tr>
                @if(!empty($isRestaurant))
                    <th style="width: 11%;">Código</th>
                    <th style="width: 24%;">Nombre</th>
                    <th style="width: 13%;">Presentación / Unidad</th>
                    <th style="width: 12%;">Marca</th>
                    <th style="width: 7%;">Tipo</th>
                    <th style="width: 7%;">Refrigerado</th>
                    <th style="width: 6%;" class="text-right">Punto Reorden</th>
                    <th style="width: 7%;" class="text-right">Stock</th>
                    <th style="width: 8%;">Próx. Vencimiento</th>
                @elseif(!empty($isMiniMarket))
                    <th style="width: 11%;">Código</th>
                    <th style="width: 23%;">Nombre</th>
                    <th style="width: 12%;">Presentación / Unidad</th>
                    <th style="width: 11%;">Marca</th>
                    <th style="width: 11%;">Categoría</th>
                    <th style="width: 6%;">Refrigerado</th>
                    <th style="width: 6%;" class="text-right">Punto Reorden</th>
                    <th style="width: 6%;" class="text-right">Stock</th>
                    <th style="width: 8%;">Próx. Vencimiento</th>
                @elseif(!empty($isSportsRental))
                    <th style="width: 13%;">Código</th>
                    <th style="width: 31%;">Nombre</th>
                    <th style="width: 15%;">Marca</th>
                    <th style="width: 15%;">Categoría</th>
                    <th style="width: 8%;" class="text-right">Punto Reorden</th>
                    <th style="width: 8%;" class="text-right">Stock</th>
                @elseif(!empty($isSaasAdmin))
                    <th style="width: 14%;">Código</th>
                    <th style="width: 36%;">Nombre / Plan</th>
                    <th style="width: 22%;">Categoría</th>
                    <th style="width: 12%;">Estado</th>
                @else
                    <th style="width: 11%;">Código</th>
                    <th style="width: 24%;">Nombre</th>
                    <th style="width: 13%;">P. Activo</th>
                    <th style="width: 12%;">Laboratorio</th>
                    <th style="width: 10%;">Grupo</th>
                    <th style="width: 5%;">PSI</th>
                    <th style="width: 5%;">Frío</th>
                    <th style="width: 6%;" class="text-right">Reord.</th>
                    <th style="width: 7%;" class="text-right">Stock</th>
                    <th style="width: 8%;">Venc.</th>
                @endif
                @if(!empty($canViewCost))
                    <th style="width: 8%;" class="text-right">Costo</th>
                @endif
                @if(!empty($canViewPrice))
                    <th style="width: 8%;" class="text-right">P.V.P</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach($products as $product)
                <tr>
                    @if(!empty($isRestaurant))
                        @php($presText = trim(($product->presentation ? (string) $product->presentation : '') . ($product->unit_of_measure ? ' ' . $product->unit_of_measure : '')))
                        <td>{{ $product->barcode ?: $product->id }}</td>
                        <td class="text-bold">{{ $product->name }}</td>
                        <td>{{ $presText !== '' ? $presText : '—' }}</td>
                        <td>{{ $product->laboratory->name ?? 'N/A' }}</td>
                        <td>{{ $product->no_pvp ? 'Insumo' : 'PVP' }}</td>
                        <td>{{ $product->requires_cold_chain ? 'Sí' : 'No' }}</td>
                        <td class="text-right">{{ $product->reorder_point !== null ? number_format((float) $product->reorder_point, 0) : '—' }}</td>
                        <td class="text-right">{{ number_format((float) ($product->stock_calculado ?? 0), 2) }}</td>
                        <td>{{ $product->next_expiration_date ? substr((string) $product->next_expiration_date, 0, 10) : '—' }}</td>
                    @elseif(!empty($isMiniMarket))
                        @php($presText = trim(($product->presentation ? (string) $product->presentation : '') . ($product->unit_of_measure ? ' ' . $product->unit_of_measure : '')))
                        <td>{{ $product->barcode ?: $product->id }}</td>
                        <td class="text-bold">{{ $product->name }}</td>
                        <td>{{ $presText !== '' ? $presText : '—' }}</td>
                        <td>{{ $product->laboratory->name ?? 'N/A' }}</td>
                        <td>{{ $product->category->name ?? 'N/A' }}</td>
                        <td>{{ $product->requires_cold_chain ? 'Sí' : 'No' }}</td>
                        <td class="text-right">{{ $product->reorder_point !== null ? number_format((float) $product->reorder_point, 0) : '—' }}</td>
                        <td class="text-right">{{ number_format((float) ($product->stock_calculado ?? 0), 2) }}</td>
                        <td>{{ $product->next_expiration_date ? substr((string) $product->next_expiration_date, 0, 10) : '—' }}</td>
                    @elseif(!empty($isSportsRental))
                        <td>{{ $product->barcode ?: $product->id }}</td>
                        <td class="text-bold">{{ $product->name }}</td>
                        <td>{{ $product->laboratory->name ?? 'N/A' }}</td>
                        <td>{{ $product->category->name ?? 'N/A' }}</td>
                        <td class="text-right">{{ $product->reorder_point !== null ? number_format((float) $product->reorder_point, 0) : '—' }}</td>
                        <td class="text-right">{{ number_format((float) ($product->stock_calculado ?? 0), 2) }}</td>
                    @elseif(!empty($isSaasAdmin))
                        <td>{{ $product->barcode ?: $product->id }}</td>
                        <td class="text-bold">{{ $product->name }}</td>
                        <td>{{ $product->category->name ?? 'N/A' }}</td>
                        <td>{{ ($product->is_active !== false && $product->is_active !== 0) ? 'Activo' : 'Inactivo' }}</td>
                    @else
                        <td>{{ $product->barcode ?: $product->id }}</td>
                        <td class="text-bold">{{ $product->name }}</td>
                        <td>{{ $product->active_ingredient ?: '—' }}</td>
                        <td>{{ $product->laboratory->name ?? 'N/A' }}</td>
                        <td>{{ $product->group->name ?? '—' }}</td>
                        <td>{{ $product->psychotropic ? 'Sí' : 'No' }}</td>
                        <td>{{ $product->requires_cold_chain ? 'Sí' : 'No' }}</td>
                        <td class="text-right">{{ $product->reorder_point !== null ? number_format((float) $product->reorder_point, 0) : '—' }}</td>
                        <td class="text-right">{{ number_format((float) ($product->stock_calculado ?? 0), 2) }}</td>
                        <td>{{ $product->next_expiration_date ? substr((string) $product->next_expiration_date, 0, 10) : '—' }}</td>
                    @endif
                    @if(!empty($canViewCost))
                        <td class="text-right">${{ number_format((float) ($product->unit_cost ?? 0), 2) }}</td>
                    @endif
                    @if(!empty($canViewPrice))
                        <td class="text-right text-bold">
                            @if(!empty($isRestaurant) && $product->no_pvp)
                                —
                            @else
                                ${{ number_format((float) ($product->sale_price ?? 0), 2) }}
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>
</body>
</html>
