<?php

namespace App\Services\Siat\Sectores;

use App\Models\Factura;
use App\Services\SiatXmlBuilder;
use DOMElement;

class CompraVentaSector extends AbstractSectorStrategy
{
    public function codigo(): int
    {
        return Factura::SECTOR_COMPRA_VENTA;
    }

    public function sufijoXml(): string
    {
        return 'CompraVenta';
    }

    public function reglasValidacion(string $prefijo = ''): array
    {
        return [
            "{$prefijo}detalle.*.numero_serie" => 'nullable|string|max:100',
            "{$prefijo}detalle.*.numero_imei"  => 'nullable|string|max:100',
        ];
    }

    public function extraerDatosDetalle(array $linea): array
    {
        return array_filter([
            'numero_serie' => $linea['numero_serie'] ?? null,
            'numero_imei'  => $linea['numero_imei'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function agregarNodosDetalleDespuesSubtotal(SiatXmlBuilder $xml, DOMElement $detail, object $item): void
    {
        $extra = is_array($item->facdetextra ?? null) ? $item->facdetextra : [];

        $xml->appendOptionalText($detail, 'numeroSerie', $extra['numero_serie'] ?? null);
        $xml->appendOptionalText($detail, 'numeroImei', $extra['numero_imei'] ?? null);
    }
}