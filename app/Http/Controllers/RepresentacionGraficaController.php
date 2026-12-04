<?php

namespace App\Http\Controllers;

use App\Models\Factura;
use App\Models\Moneda;
use App\Models\UnidadMedida;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\View\View;

/**
 * Vista web pública de la Representación Gráfica de una factura —
 * Art. 26.I.b) de la RND 102100000011. Pública a propósito: el CUF actúa
 * como token de acceso no adivinable, igual que el validador del SIN.
 */
class RepresentacionGraficaController extends Controller
{
    public function show(string $cuf): View
    {
        $factura = Factura::where('faccuf', $cuf)
            ->with(['detalles', 'emisor'])
            ->firstOrFail();

        $qrSvg = (new Builder(
            writer: new SvgWriter(),
            data: $factura->qrUrl(),
            size: 220,
            margin: 5,
        ))->build()->getString();

        $codigosUnidad = $factura->detalles
            ->pluck('facdetunimed')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $unidades = empty($codigosUnidad)
            ? []
            : UnidadMedida::whereIn('unicod', $codigosUnidad)
                ->get()
                ->mapWithKeys(fn ($u) => [
                    (int) $u->unicod => $u->unidesc ?? $u->uninom ?? (string) $u->unicod,
                ])
                ->all();

        $codigoMoneda   = (int) ($factura->faccodmon ?: 1);
        $monedaRegistro = Moneda::where('moncod', $codigoMoneda)->first();
        $nombreMoneda   = mb_strtoupper(
            $monedaRegistro?->mondesc ?? $monedaRegistro?->monnom ?? 'BOLIVIANOS',
            'UTF-8'
        );

        $subtituloFiscal = match ((int) ($factura->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)) {
            Factura::TIPO_SIN_CREDITO_FISCAL => '(Sin Derecho a Crédito Fiscal)',
            Factura::TIPO_DOCUMENTO_AJUSTE   => '(Documento de Ajuste)',
            default                          => '(Con Derecho a Crédito Fiscal)',
        };

        $subtotalDetalles = (float) $factura->detalles->sum('facdetsub');

        return view('factura.representacion-grafica', [
            'factura'          => $factura,
            'qrSvg'            => $qrSvg,
            'leyendas'         => $factura->leyendas(),
            'unidades'         => $unidades,
            'subtituloFiscal'  => $subtituloFiscal,
            'subtotalDetalles' => $subtotalDetalles,
            'montoLiteral'     => $this->montoEnLetras((float) $factura->facmonto, $nombreMoneda),
        ]);
    }

    private function montoEnLetras(float $monto, string $moneda): string
    {
        $absoluto = abs($monto);
        $entero   = (int) floor($absoluto);
        $centavos = (int) round(($absoluto - $entero) * 100);

        if ($centavos >= 100) {
            $entero++;
            $centavos = 0;
        }

        $texto    = $this->enteroALetras($entero);
        $fraccion = str_pad((string) $centavos, 2, '0', STR_PAD_LEFT);

        return "{$texto} {$fraccion}/100 {$moneda}";
    }

    private function enteroALetras(int $n): string
    {
        if ($n === 0) {
            return 'CERO';
        }

        $basicos = [
            1 => 'UNO', 2 => 'DOS', 3 => 'TRES', 4 => 'CUATRO', 5 => 'CINCO',
            6 => 'SEIS', 7 => 'SIETE', 8 => 'OCHO', 9 => 'NUEVE', 10 => 'DIEZ',
            11 => 'ONCE', 12 => 'DOCE', 13 => 'TRECE', 14 => 'CATORCE', 15 => 'QUINCE',
            16 => 'DIECISÉIS', 17 => 'DIECISIETE', 18 => 'DIECIOCHO', 19 => 'DIECINUEVE',
            20 => 'VEINTE', 21 => 'VEINTIUNO', 22 => 'VEINTIDÓS', 23 => 'VEINTITRÉS',
            24 => 'VEINTICUATRO', 25 => 'VEINTICINCO', 26 => 'VEINTISÉIS', 27 => 'VEINTISIETE',
            28 => 'VEINTIOCHO', 29 => 'VEINTINUEVE',
        ];

        if ($n < 30) {
            return $basicos[$n];
        }

        if ($n < 100) {
            $decenas = [
                3 => 'TREINTA', 4 => 'CUARENTA', 5 => 'CINCUENTA',
                6 => 'SESENTA', 7 => 'SETENTA', 8 => 'OCHENTA', 9 => 'NOVENTA',
            ];
            $d = intdiv($n, 10);
            $r = $n % 10;

            return $r > 0 ? "{$decenas[$d]} Y {$basicos[$r]}" : $decenas[$d];
        }

        if ($n === 100) {
            return 'CIEN';
        }

        if ($n < 1000) {
            $centenas = [
                1 => 'CIENTO', 2 => 'DOSCIENTOS', 3 => 'TRESCIENTOS',
                4 => 'CUATROCIENTOS', 5 => 'QUINIENTOS', 6 => 'SEISCIENTOS',
                7 => 'SETECIENTOS', 8 => 'OCHOCIENTOS', 9 => 'NOVECIENTOS',
            ];
            $c = intdiv($n, 100);
            $r = $n % 100;

            return $r > 0 ? "{$centenas[$c]} " . $this->enteroALetras($r) : $centenas[$c];
        }

        if ($n < 1000000) {
            $miles = intdiv($n, 1000);
            $r     = $n % 1000;
            $base  = $miles === 1 ? 'MIL' : $this->apocopeUno($this->enteroALetras($miles)) . ' MIL';

            return $r > 0 ? "{$base} " . $this->enteroALetras($r) : $base;
        }

        $millones = intdiv($n, 1000000);
        $r        = $n % 1000000;
        $base     = $millones === 1
            ? 'UN MILLÓN'
            : $this->apocopeUno($this->enteroALetras($millones)) . ' MILLONES';

        return $r > 0 ? "{$base} " . $this->enteroALetras($r) : $base;
    }

    private function apocopeUno(string $texto): string
    {
        if (str_ends_with($texto, 'VEINTIUNO')) {
            return substr($texto, 0, -9) . 'VEINTIÚN';
        }

        return (string) preg_replace('/UNO$/u', 'UN', $texto);
    }
}