<?php

namespace App\Services\Siat\Sectores;

use App\Models\Factura;
use App\Services\SiatXmlBuilder;
use DOMElement;

interface SectorStrategyInterface
{
    public function codigo(): int;

    /**
     * Sufijo del nodo raíz y archivo XSD (ej. 'CompraVenta', 'Hotel', 'AlquilerBienInmueble').
     */
    public function sufijoXml(): string;

    /**
     * Reglas de validación Laravel específicas de este sector.
     */
    public function reglasValidacion(string $prefijo = ''): array;

    /**
     * Extrae los datos específicos de cabecera para persistir en facturas.facdatosextra.
     */
    public function extraerDatosCabecera(array $datos): array;

    /**
     * Extrae los datos específicos de cada línea para persistir en factura_detalles.facdetextra.
     */
    public function extraerDatosDetalle(array $linea): array;

    /**
     * Inserta nodos propios del sector en <cabecera> (entre <codigoCliente> y <codigoMetodoPago>).
     */
    public function agregarNodosCabecera(SiatXmlBuilder $xml, DOMElement $header, Factura $factura): void;

    /**
     * Inserta nodos propios del sector en <detalle> justo antes de <descripcion>.
     */
    public function agregarNodosDetalleAntesDescripcion(SiatXmlBuilder $xml, DOMElement $detail, object $item): void;

    /**
     * Inserta nodos propios del sector en <detalle> justo después de <subTotal>.
     */
    public function agregarNodosDetalleDespuesSubtotal(SiatXmlBuilder $xml, DOMElement $detail, object $item): void;

    /**
     * Bloque opcional adicional para el JSON de respuesta en FacturaController::payload().
     */
    public function payloadRespuesta(Factura $factura): array;
}