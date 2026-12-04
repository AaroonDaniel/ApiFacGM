<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="robots" content="noindex, nofollow">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Factura N&deg; {{ $factura->facnro }} - {{ $factura->emisor->emirazsoc }}</title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: Arial, Helvetica, sans-serif;
            font-size: 9.5pt;
            color: #111;
            max-width: 760px;
            margin: 20px auto;
            padding: 0 16px;
        }

        .encabezado {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin-bottom: 12px;
        }

        .emisor-bloque {
            flex: 1;
        }

        .emisor-bloque h1 {
            font-size: 12.5pt;
            margin: 0 0 4px 0;
        }

        .emisor-datos {
            font-size: 8.5pt;
            line-height: 1.45;
        }

        .fiscal-bloque {
            width: 280px;
            border: 1px solid #bbb;
            padding: 8px 10px;
            font-size: 8.5pt;
            line-height: 1.45;
            word-break: break-all;
        }

        .titulo-factura {
            text-align: center;
            margin: 10px 0 14px 0;
        }

        .titulo-factura h2 {
            font-size: 13pt;
            margin: 0;
            letter-spacing: 0.5px;
        }

        .titulo-factura p {
            font-size: 8.5pt;
            margin: 2px 0 0 0;
        }

        .cliente-datos {
            font-size: 9pt;
            line-height: 1.5;
            margin-bottom: 12px;
            padding: 8px 10px;
            background: #fafafa;
            border: 1px solid #e0e0e0;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin: 12px 0;
            font-size: 8.5pt;
        }

        th,
        td {
            border: 1px solid #ccc;
            padding: 6px 7px;
            text-align: left;
        }

        th {
            background: #f2f2f2;
            font-weight: bold;
        }

        .num {
            text-align: right;
            white-space: nowrap;
        }

        .totales-tabla {
            width: 340px;
            margin-left: auto;
            margin-top: 4px;
            font-size: 9pt;
        }

        .totales-tabla td {
            padding: 4px 8px;
        }

        .totales-tabla .fila-destacada td {
            font-weight: bold;
            background: #f2f2f2;
        }

        .literal {
            margin: 10px 0 16px 0;
            font-size: 8.5pt;
            font-weight: bold;
        }

        .pie-legal {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-top: 16px;
            padding-top: 12px;
            border-top: 1px solid #ccc;
        }

        .leyendas {
            flex: 1;
        }

        .leyendas p {
            font-size: 8pt;
            color: #222;
            margin: 4px 0;
            line-height: 1.35;
        }

        .qr-bloque {
            text-align: center;
            flex-shrink: 0;
        }

        .qr-bloque svg {
            background: #fff;
            width: 3.5cm;
            height: 3.5cm;
            display: block;
        }

        .estado-banner {
            font-size: 9.5pt;
            font-weight: bold;
            text-align: center;
            padding: 7px 10px;
            margin-bottom: 12px;
            border: 1px solid #8a1f1f;
            background: #fde2e2;
            color: #8a1f1f;
        }

        @media print {
            body {
                margin: 0;
                max-width: none;
            }
        }
    </style>
</head>

<body>
    @if ($factura->facest === \App\Models\Factura::ESTADO_ANULADA)
    <div class="estado-banner">FACTURA ANULADA</div>
    @elseif ($factura->facsiatest === \App\Models\Factura::SIAT_RECHAZADA)
    <div class="estado-banner">FACTURA RECHAZADA POR EL SIN</div>
    @endif

    <div class="encabezado">
        <div class="emisor-bloque">
            <h1>{{ $factura->emisor->emirazsoc }}</h1>
            <div class="emisor-datos">
                <strong>{{ (int) $factura->facsuc === 0 ? 'CASA MATRIZ' : 'SUCURSAL N° ' . $factura->facsuc }}</strong><br>
                Punto de Venta: {{ $factura->facpdv }}<br>
                {{ $factura->emisor->emidir }}<br>
                {{ $factura->emisor->emimun }}<br>
                @if ($factura->emisor->emitel)
                Tel&eacute;fono: {{ $factura->emisor->emitel }}
                @endif
            </div>
        </div>

        <div class="fiscal-bloque">
            <strong>NIT:</strong> {{ $factura->emisor->eminit }}<br>
            <strong>FACTURA N&deg;:</strong> {{ $factura->facnro }}<br>
            <strong>C&Oacute;D. AUTORIZACI&Oacute;N (CUF):</strong><br>
            {{ $factura->faccuf }}
        </div>
    </div>

    <div class="titulo-factura">
        <h2>FACTURA</h2>
        <p>{{ $subtituloFiscal }}</p>
    </div>

    <div class="cliente-datos">
        <strong>Fecha de Emisi&oacute;n:</strong> {{ $factura->fachora?->format('d/m/Y H:i:s') }}<br>
        <strong>Nombre / Raz&oacute;n Social:</strong> {{ $factura->facnomrazon }}<br>
        <strong>NIT / CI / CEX:</strong> {{ $factura->facnumdoc }}@if ($factura->faccompl)-{{ $factura->faccompl }}@endif
        &nbsp;|&nbsp;
        <strong>C&oacute;d. Cliente:</strong> {{ $factura->facnumdoc }}
    </div>

    <table>
        <thead>
            <tr>
                <th>C&oacute;digo</th>
                <th class="num">Cantidad</th>
                <th>Unidad de Medida</th>
                <th>Descripci&oacute;n</th>
                <th class="num">Precio Unitario</th>
                <th class="num">Descuento</th>
                <th class="num">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($factura->detalles as $item)
            <tr>
                <td>{{ $item->facdetcodprod }}</td>
                <td class="num">{{ number_format((float) $item->facdetcnt, 2) }}</td>
                <td>{{ $unidades[(int) $item->facdetunimed] ?? $item->facdetunimed }}</td>
                <td>{{ $item->facdetdesc }}</td>
                <td class="num">{{ number_format((float) $item->facdetprc, 2) }}</td>
                <td class="num">{{ number_format((float) ($item->facdetdscto ?? 0), 2) }}</td>
                <td class="num">{{ number_format((float) $item->facdetsub, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totales-tabla">
        <tbody>
            <tr>
                <td>SUBTOTAL Bs</td>
                <td class="num">{{ number_format($subtotalDetalles, 2) }}</td>
            </tr>
            @if ((float) ($factura->facdesc ?? 0) > 0)
            <tr>
                <td>(-) DESCUENTO Bs</td>
                <td class="num">{{ number_format((float) $factura->facdesc, 2) }}</td>
            </tr>
            @endif
            @if ((float) ($factura->facmontogiftcard ?? 0) > 0)
            <tr>
                <td>(-) MONTO GIFT CARD Bs</td>
                <td class="num">{{ number_format((float) $factura->facmontogiftcard, 2) }}</td>
            </tr>
            @endif
            <tr class="fila-destacada">
                <td>TOTAL Bs</td>
                <td class="num">{{ number_format((float) $factura->facmonto, 2) }}</td>
            </tr>
            @if ((int) ($factura->factipfac ?? \App\Models\Factura::TIPO_CON_CREDITO_FISCAL) === \App\Models\Factura::TIPO_CON_CREDITO_FISCAL)
            <tr class="fila-destacada">
                <td>IMPORTE BASE CR&Eacute;DITO FISCAL Bs</td>
                <td class="num">{{ number_format((float) $factura->facmontoiva, 2) }}</td>
            </tr>
            @endif
        </tbody>
    </table>

    <div class="literal">
        Son: {{ $montoLiteral }}
    </div>

    <div class="pie-legal">
        <div class="leyendas">
            @foreach ($leyendas as $leyenda)
            <p>{{ $leyenda }}</p>
            @endforeach
        </div>
        <div class="qr-bloque">
            {!! $qrSvg !!}
        </div>
    </div>
</body>

</html>