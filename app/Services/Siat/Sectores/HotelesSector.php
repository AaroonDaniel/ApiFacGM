<?php

namespace App\Services\Siat\Sectores;

use App\Models\Factura;
use App\Services\SiatXmlBuilder;
use Carbon\Carbon;
use DOMElement;

class HotelesSector extends AbstractSectorStrategy
{
    public function codigo(): int
    {
        return Factura::SECTOR_HOTELES;
    }

    public function sufijoXml(): string
    {
        return 'Hotel';
    }

    public function reglasValidacion(string $prefijo = ''): array
    {
        return [
            "{$prefijo}cantidad_huespedes"                                    => 'nullable|integer|min:0',
            "{$prefijo}cantidad_habitaciones"                                 => 'nullable|integer|min:0',
            "{$prefijo}cantidad_mayores"                                      => 'nullable|integer|min:0',
            "{$prefijo}cantidad_menores"                                      => 'nullable|integer|min:0',
            "{$prefijo}fecha_ingreso_hospedaje"                               => 'nullable|date',
            "{$prefijo}detalle.*.codigo_tipo_habitacion"                      => 'nullable|integer|min:1',
            "{$prefijo}detalle.*.detalle_huespedes"                           => 'nullable|array',
            "{$prefijo}detalle.*.detalle_huespedes.*.nombreHuesped"           => 'required|string|max:150',
            "{$prefijo}detalle.*.detalle_huespedes.*.documentoIdentificacion" => 'required|string|max:30',
            "{$prefijo}detalle.*.detalle_huespedes.*.codigoPais"              => 'required|string|max:10',
        ];
    }

    public function extraerDatosCabecera(array $datos): array
    {
        $fecha = isset($datos['fecha_ingreso_hospedaje'])
            ? Carbon::parse($datos['fecha_ingreso_hospedaje'])->format('Y-m-d\TH:i:s.v')
            : null;

        return array_filter([
            'cantidad_huespedes'      => $datos['cantidad_huespedes'] ?? null,
            'cantidad_habitaciones'   => $datos['cantidad_habitaciones'] ?? null,
            'cantidad_mayores'        => $datos['cantidad_mayores'] ?? null,
            'cantidad_menores'        => $datos['cantidad_menores'] ?? null,
            'fecha_ingreso_hospedaje' => $fecha,
        ], fn ($v) => $v !== null);
    }

    public function extraerDatosDetalle(array $linea): array
    {
        return array_filter([
            'codigo_tipo_habitacion' => $linea['codigo_tipo_habitacion'] ?? null,
            'detalle_huespedes'      => $linea['detalle_huespedes'] ?? null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    public function agregarNodosCabecera(SiatXmlBuilder $xml, DOMElement $header, Factura $factura): void
    {
        $extra = is_array($factura->facdatosextra) ? $factura->facdatosextra : [];

        $xml->appendOptionalText($header, 'cantidadHuespedes', $factura->faccanthuesp ?? ($extra['cantidad_huespedes'] ?? null));
        $xml->appendOptionalText($header, 'cantidadHabitaciones', $factura->faccanthab ?? ($extra['cantidad_habitaciones'] ?? null));
        $xml->appendOptionalText($header, 'cantidadMayores', $factura->faccantmay ?? ($extra['cantidad_mayores'] ?? null));
        $xml->appendOptionalText($header, 'cantidadMenores', $factura->faccantmen ?? ($extra['cantidad_menores'] ?? null));

        $fechaIngreso = $factura->facfchingreso ?? ($extra['fecha_ingreso_hospedaje'] ?? null);
        if (!empty($fechaIngreso)) {
            $xml->appendText($header, 'fechaIngresoHospedaje', Carbon::parse($fechaIngreso)->format('Y-m-d\TH:i:s.v'));
        } else {
            $xml->appendNil($header, 'fechaIngresoHospedaje');
        }
    }

    public function agregarNodosDetalleAntesDescripcion(SiatXmlBuilder $xml, DOMElement $detail, object $item): void
    {
        $extra   = is_array($item->facdetextra ?? null) ? $item->facdetextra : [];
        $tipoHab = $item->facdettipohab ?? ($extra['codigo_tipo_habitacion'] ?? null);

        $xml->appendOptionalText($detail, 'codigoTipoHabitacion', $tipoHab);
    }

    public function agregarNodosDetalleDespuesSubtotal(SiatXmlBuilder $xml, DOMElement $detail, object $item): void
    {
        $extra            = is_array($item->facdetextra ?? null) ? $item->facdetextra : [];
        $detalleHuespedes = $item->facdetdethuesp ?? ($extra['detalle_huespedes'] ?? null);

        if (is_array($detalleHuespedes)) {
            $detalleHuespedes = empty($detalleHuespedes)
                ? null
                : json_encode($detalleHuespedes, JSON_UNESCAPED_UNICODE);
        }

        $xml->appendOptionalText($detail, 'detalleHuespedes', $detalleHuespedes);
    }

    public function payloadRespuesta(Factura $factura): array
    {
        $extra = is_array($factura->facdatosextra) ? $factura->facdatosextra : [];
        $fecha = $factura->facfchingreso
            ? $factura->facfchingreso->format('Y-m-d\TH:i:s.v')
            : ($extra['fecha_ingreso_hospedaje'] ?? null);

        return [
            'hospedaje' => [
                'cantidad_huespedes'      => $factura->faccanthuesp ?? ($extra['cantidad_huespedes'] ?? null),
                'cantidad_habitaciones'   => $factura->faccanthab ?? ($extra['cantidad_habitaciones'] ?? null),
                'cantidad_mayores'        => $factura->faccantmay ?? ($extra['cantidad_mayores'] ?? null),
                'cantidad_menores'        => $factura->faccantmen ?? ($extra['cantidad_menores'] ?? null),
                'fecha_ingreso_hospedaje' => $fecha,
            ],
        ];
    }
}