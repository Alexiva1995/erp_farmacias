<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pago Procesado Exitosamente — TOVA</title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
            background-color: #f0f2f5;
            padding: 30px 10px;
            color: #1a1a2e;
        }
        .wrapper {
            max-width: 580px;
            margin: 0 auto;
            background: #ffffff;
            border-radius: 16px;
            overflow: hidden;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            border: 1px solid #e8eaf0;
        }
        .header {
            background: linear-gradient(135deg, #7A0099 0%, #E20074 100%);
            padding: 36px 24px;
            text-align: center;
        }
        .header-brand {
            font-size: 32px;
            font-weight: 900;
            color: #ffffff;
            letter-spacing: 2px;
            line-height: 1;
            margin-bottom: 4px;
        }
        .badge {
            display: inline-block;
            background: rgba(255, 255, 255, 0.2);
            color: #ffffff;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.5px;
            padding: 6px 16px;
            border-radius: 20px;
            margin-top: 14px;
        }
        .content {
            padding: 32px 26px;
        }
        .status-pill {
            display: inline-block;
            background: #dcfce7;
            color: #15803d;
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            padding: 5px 12px;
            border-radius: 999px;
            margin-bottom: 12px;
        }
        .title {
            font-size: 21px;
            font-weight: 800;
            color: #1a1a2e;
            margin-bottom: 8px;
        }
        .subtitle {
            font-size: 14px;
            color: #6b7280;
            line-height: 1.55;
            margin-bottom: 22px;
        }
        .next-date-box {
            background: linear-gradient(135deg, rgba(122, 0, 153, 0.07), rgba(226, 0, 116, 0.07));
            border-left: 4px solid #E20074;
            border-radius: 10px;
            padding: 18px;
            margin-bottom: 22px;
        }
        .next-date-label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: #7A0099;
            margin-bottom: 4px;
        }
        .next-date-value {
            font-size: 22px;
            font-weight: 800;
            color: #1a1a2e;
        }
        .next-date-sub {
            font-size: 13px;
            color: #4b5563;
            margin-top: 4px;
        }
        .invoice-card {
            background: #f8f9fc;
            border: 1px solid #e8eaf0;
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 22px;
        }
        .invoice-table {
            width: 100%;
            border-collapse: collapse;
        }
        .invoice-table td {
            padding: 9px 0;
            font-size: 14px;
            border-bottom: 1px solid #edf0f5;
        }
        .invoice-table tr:last-child td {
            border-bottom: none;
            padding-bottom: 0;
        }
        .invoice-table tr:first-child td {
            padding-top: 0;
        }
        .invoice-label {
            color: #6b7280;
            font-weight: 600;
            width: 45%;
        }
        .invoice-value {
            color: #1a1a2e;
            font-weight: 700;
            text-align: right;
        }
        .cta-box {
            text-align: center;
            margin-top: 18px;
            margin-bottom: 8px;
        }
        .cta-btn {
            display: inline-block;
            background: linear-gradient(135deg, #7A0099 0%, #E20074 100%);
            color: #ffffff !important;
            text-decoration: none;
            font-weight: 700;
            font-size: 14px;
            padding: 12px 24px;
            border-radius: 10px;
        }
        .footer {
            background: #1a1a2e;
            padding: 22px;
            text-align: center;
            color: rgba(255, 255, 255, 0.6);
            font-size: 12px;
            line-height: 1.5;
        }
        .footer strong {
            color: #ffffff;
        }
    </style>
</head>
<body>
    <div class="wrapper">
        <!-- Cabecera de Marca TOVA -->
        <div class="header">
            @if(file_exists(public_path('logo.png')))
                <div>
                    <img src="{{ $message->embed(public_path('logo.png')) }}" alt="TOVA" style="max-width: 170px; height: auto; background: #ffffff; padding: 8px 18px; border-radius: 12px; display: inline-block;">
                </div>
            @else
                <div class="header-brand">TOVA</div>
            @endif
            <div>
                <span class="badge">Confirmación de Pago</span>
            </div>
        </div>

        <!-- Contenido -->
        <div class="content">
            <span class="status-pill">Pago Aprobado</span>
            <h2 class="title">Tu pago fue procesado exitosamente</h2>
            <p class="subtitle">
                Hola{{ !empty($data['company_name']) ? ', equipo de ' . $data['company_name'] : '' }}:
                hemos registrado y verificado tu pago correctamente. Tu licencia y acceso a la plataforma se encuentran activos.
            </p>

            <!-- Próxima fecha de pago -->
            <div class="next-date-box">
                <div class="next-date-label">Próxima Fecha de Pago</div>
                <div class="next-date-value">{{ $data['next_payment_date'] ?? 'Por definir' }}</div>
                <div class="next-date-sub">
                    Tu servicio queda vigente hasta esa fecha sin interrupciones.
                </div>
            </div>

            <!-- Detalle del comprobante -->
            <div class="invoice-card">
                <table class="invoice-table">
                    @if(!empty($data['receipt_number']))
                    <tr>
                        <td class="invoice-label">N° de Recibo:</td>
                        <td class="invoice-value">{{ $data['receipt_number'] }}</td>
                    </tr>
                    @endif
                    @if(!empty($data['site_name']))
                    <tr>
                        <td class="invoice-label">Plataforma:</td>
                        <td class="invoice-value"><a href="{{ $data['site_url'] ?? 'https://tovaerp.com/' }}" target="_blank" style="color: #7A0099; text-decoration: none;">{{ $data['site_name'] }}</a></td>
                    </tr>
                    @endif
                    @if(!empty($data['plan_name']))
                    <tr>
                        <td class="invoice-label">Plan Activo:</td>
                        <td class="invoice-value">{{ $data['plan_name'] }}</td>
                    </tr>
                    @endif
                    <tr>
                        <td class="invoice-label">Monto Procesado:</td>
                        <td class="invoice-value" style="color: #16a34a;">${{ number_format((float) ($data['amount_usd'] ?? 0), 2, '.', ',') }} USD</td>
                    </tr>
                    @if(!empty($data['payment_method']))
                    <tr>
                        <td class="invoice-label">Método de Pago:</td>
                        <td class="invoice-value">{{ $data['payment_method'] }}</td>
                    </tr>
                    @endif
                    @if(!empty($data['reference_number']))
                    <tr>
                        <td class="invoice-label">Referencia:</td>
                        <td class="invoice-value">{{ $data['reference_number'] }}</td>
                    </tr>
                    @endif
                    @if(!empty($data['paid_at']))
                    <tr>
                        <td class="invoice-label">Fecha de Procesamiento:</td>
                        <td class="invoice-value">{{ $data['paid_at'] }}</td>
                    </tr>
                    @endif
                    @if(!empty($data['period']))
                    <tr>
                        <td class="invoice-label">Período Cubierto:</td>
                        <td class="invoice-value">{{ $data['period'] }}</td>
                    </tr>
                    @endif
                </table>
            </div>

            @if(!empty($data['site_url']))
            <div class="cta-box">
                <a href="{{ $data['site_url'] }}" target="_blank" class="cta-btn">
                    Ir a mi Plataforma TOVA
                </a>
            </div>
            @endif

            <p style="font-size: 13px; color: #6b7280; margin-top: 20px; line-height: 1.5;">
                Conserva este correo como comprobante de tu renovación. Ante cualquier consulta, responde a este mensaje y con gusto te atenderemos.
            </p>
        </div>

        <!-- Footer -->
        <div class="footer">
            <p>Gracias por confiar en <strong>TOVA</strong>.</p>
            <p style="margin-top: 4px;">Soporte y atención continua para tu negocio.</p>
        </div>
    </div>
</body>
</html>
