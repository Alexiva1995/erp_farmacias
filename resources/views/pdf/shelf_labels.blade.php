<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Habladores de Anaquel</title>
    <style>
        @page {
            margin: {{ $format === 'thermal' ? '6px' : '18px' }};
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            margin: 0;
            padding: 0;
            color: #111827;
        }
        .grid-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 8px;
        }
        .label-cell {
            width: 33.33%;
            vertical-align: top;
            border: 1.5px solid #1f2937;
            border-radius: 6px;
            padding: 8px;
            background: #ffffff;
        }
        .label-name {
            font-size: 9px;
            font-weight: bold;
            text-transform: uppercase;
            line-height: 1.2;
            height: 22px;
            overflow: hidden;
            margin-bottom: 3px;
        }
        .label-sub {
            font-size: 7.5px;
            color: #4b5563;
            text-transform: uppercase;
            white-space: nowrap;
            overflow: hidden;
            margin-bottom: 6px;
        }
        .label-price-box {
            background: #f3f4f6;
            border-radius: 4px;
            padding: 5px 6px;
            text-align: center;
            margin-bottom: 6px;
        }
        .label-price {
            font-size: 16px;
            font-weight: bold;
            color: #111827;
        }
        .label-iva {
            font-size: 8px;
            font-weight: bold;
            color: #059669;
            margin-left: 3px;
        }
        .barcode-box {
            border-top: 1px dashed #9ca3af;
            padding-top: 4px;
            text-align: center;
            font-family: 'DejaVu Sans Mono', monospace;
            font-size: 8px;
            letter-spacing: 1px;
            color: #374151;
        }
        .thermal-card {
            border: 1px solid #111827;
            padding: 8px;
            margin-bottom: 10px;
            border-bottom: 2px dashed #000000;
            page-break-inside: avoid;
        }
        .thermal-price {
            font-size: 20px;
            font-weight: bold;
            text-align: center;
            margin: 6px 0;
        }
    </style>
</head>
<body>
@if($format === 'thermal')
    @foreach($labels as $label)
        <div class="thermal-card">
            <div class="label-name" style="height: auto; font-size: 10px;">{{ $label['name'] }}</div>
            @if(!empty($label['subtitle']))
                <div class="label-sub">{{ $label['subtitle'] }}</div>
            @endif
            <div class="thermal-price">
                {{ $label['formatted_price'] }}
                @if($label['has_iva'])
                    <span class="label-iva">(G)</span>
                @endif
            </div>
            <div class="barcode-box">
                |||| {{ $label['barcode'] }} ||||
            </div>
        </div>
    @endforeach
@else
    <table class="grid-table">
        @foreach(array_chunk($labels, 3) as $row)
            <tr>
                @foreach($row as $label)
                    <td class="label-cell">
                        <div class="label-name">{{ $label['name'] }}</div>
                        <div class="label-sub">{{ $label['subtitle'] ?: '—' }}</div>
                        <div class="label-price-box">
                            <span class="label-price">{{ $label['formatted_price'] }}</span>
                            @if($label['has_iva'])
                                <span class="label-iva">(G)</span>
                            @endif
                        </div>
                        <div class="barcode-box">
                            |||| {{ $label['barcode'] }} ||||
                        </div>
                    </td>
                @endforeach
                @for($i = count($row); $i < 3; $i++)
                    <td style="width: 33.33%;"></td>
                @endfor
            </tr>
        @endforeach
    </table>
@endif
</body>
</html>
