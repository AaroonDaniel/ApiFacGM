<?php

namespace App\Services\Siat\Sectores;

use App\Models\Factura;
use App\Services\SiatXmlBuilder;
use DOMElement;

abstract class AbstractSectorStrategy implements SectorStrategyInterface
{
    public function reglasValidacion(string $prefijo = ''): array
    {
        return [];
    }

    public function extraerDatosCabecera(array $datos): array
    {
        return [];
    }

    public function extraerDatosDetalle(array $linea): array
    {
        return [];
    }

    public function agregarNodosCabecera(SiatXmlBuilder $xml, DOMElement $header, Factura $factura): void
    {
        // Por defecto sin nodos extra en cabecera.
    }

    public function agregarNodosDetalleAntesDescripcion(SiatXmlBuilder $xml, DOMElement $detail, object $item): void
    {
        // Por defecto sin nodos extra antes de <descripcion>.
    }

    public function agregarNodosDetalleDespuesSubtotal(SiatXmlBuilder $xml, DOMElement $detail, object $item): void
    {
        // Por defecto sin nodos extra después de <subTotal>.
    }

    public function payloadRespuesta(Factura $factura): array
    {
        return !empty($factura->facdatosextra)
            ? ['datos_extra' => $factura->facdatosextra]
            : [];
    }
}