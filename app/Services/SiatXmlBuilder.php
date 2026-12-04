<?php

namespace App\Services;

use App\Models\Emisor;
use App\Models\Factura;
use App\Models\Leyenda;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use DOMDocument;
use DOMElement;
use Exception;

/**
 * SiatXmlBuilder
 *
 * Construye el XML de la Factura (Computarizada o Electrónica en Línea)
 * de forma dinámica según el código de documento sector (ej. Sector 1
 * Compra-Venta, Sector 16 Hoteles) y la modalidad del emisor.
 */
class SiatXmlBuilder
{
    public const EMISION_ONLINE  = 1;
    public const EMISION_OFFLINE = 2;
    public const EMISION_MASIVA  = 3;

    protected Factura $factura;
    protected Emisor $emisor;
    protected string $controlCode;    // codigoControl del CUFD
    protected string $cufdCode;       // el CUFD en sí (para el nodo <cufd>)
    protected CarbonInterface $issuedAt;
    protected DOMDocument $xmlDocument;
    protected int $emissionType;
    protected ?string $cafc;
    protected string $leyenda;

    /**
     * @param Factura  $factura      Factura ya persistida con sus detalles.
     * @param Emisor   $emisor       Emisor dueño (NIT y datos fiscales).
     * @param string   $cufdCode     Código CUFD vigente.
     * @param string   $controlCode  codigoControl del CUFD.
     * @param ?int     $emissionType EMISION_ONLINE | EMISION_OFFLINE | EMISION_MASIVA (null usa factura->facemision).
     * @param ?string  $cafc         Código CAFC si es una factura manual transcrita; null para todo lo demás.
     */
    public function __construct(
        Factura $factura,
        Emisor $emisor,
        string $cufdCode,
        string $controlCode,
        ?int $emissionType = null,
        ?string $cafc = null
    ) {
        $this->factura      = $factura;
        $this->emisor       = $emisor;
        $this->cufdCode     = $cufdCode;
        $this->controlCode  = $controlCode;
        $this->emissionType = $this->normalizeEmissionType(
            $emissionType ?? (int) ($factura->facemision ?? self::EMISION_ONLINE)
        );
        $this->cafc         = $cafc;

        // Fecha/hora real de la factura. Un solo instante para CUF, fechaEmision y fechaEnvio.
        $this->issuedAt = $factura->fachora
            ? Carbon::parse($factura->fachora)
            : Carbon::now();

        // Se resuelve una sola vez acá para mantener consistencia entre XML, hash SHA-256 y GZIP.
        $this->leyenda = $this->resolverLeyenda();

        $this->xmlDocument = new DOMDocument('1.0', 'UTF-8');
        $this->xmlDocument->formatOutput = true;
    }

    /**
     * Si la factura ya tiene una leyenda persistida (p. ej. al reconstruir
     * el XML en modo offline), se reutiliza para no romper consistencia.
     * Caso contrario se elige al azar del catálogo sincronizado.
     */
    private function resolverLeyenda(): string
    {
        if (!empty($this->factura->facleyenda)) {
            return $this->factura->facleyenda;
        }

        $actividad = $this->factura->detalles->first()?->facdetacteco;

        $leyenda = $actividad
            ? Leyenda::where('leyactcod', $actividad)->inRandomOrder()->value('leydesc')
            : null;

        return $leyenda ?? config(
            'siat.leyenda_defecto',
            'Ley N° 453: El proveedor deberá entregar el producto en las modalidades y términos ofertados.'
        );
    }

    /**
     * La leyenda que efectivamente quedó en el XML — EmisionService la
     * persiste en facturas.facleyenda para que la representación gráfica
     * muestre exactamente la misma.
     */
    public function getLeyendaUsada(): string
    {
        return $this->leyenda;
    }

    private function normalizeEmissionType(int $type): int
    {
        if (!in_array($type, [self::EMISION_ONLINE, self::EMISION_OFFLINE, self::EMISION_MASIVA], true)) {
            throw new Exception("Tipo de emisión inválido: {$type}. Use 1 (online), 2 (offline) o 3 (masiva).");
        }

        return $type;
    }

    protected function resolverSector(): int
    {
        return (int) ($this->factura->facdocsec ?? Factura::SECTOR_COMPRA_VENTA);
    }

    protected function resolverTipoFactura(): int
    {
        return (int) ($this->factura->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL);
    }

    /**
     * Resuelve el nombre del nodo raíz y del esquema XSD según la modalidad
     * del emisor (1 = Electrónica, 2 = Computarizada) y el sector de la factura.
     */
    protected function resolverNombreDocumento(): string
    {
        $prefijo = (int) $this->emisor->emimod === 1
            ? 'facturaElectronica'
            : 'facturaComputarizada';

        $sufijo = match ($this->resolverSector()) {
            Factura::SECTOR_COMPRA_VENTA => 'CompraVenta',
            Factura::SECTOR_HOTELES      => 'Hotel',
            default                      => 'CompraVenta',
        };

        return $prefijo . $sufijo;
    }

    // =========================================================
    // 1. GENERACIÓN DEL CUF
    // =========================================================

    public function generateCuf(): string
    {
        return SiatUtils::buildCuf($this->controlCode, $this->issuedAt, [
            'nit'          => $this->emisor->eminit,
            'branch'       => $this->factura->facsuc,
            'modality'     => $this->emisor->emimod,
            'emissionType' => $this->emissionType,
            'invoiceType'  => $this->resolverTipoFactura(),
            'sectorDoc'    => $this->resolverSector(),
            'number'       => $this->factura->facnro,
            'pos'          => $this->factura->facpdv,
        ]);
    }

    // =========================================================
    // 2. CONSTRUCCIÓN DEL XML
    // =========================================================

    public function buildXml(): string
    {
        $this->xmlDocument = new DOMDocument('1.0', 'UTF-8');
        $this->xmlDocument->formatOutput = true;

        $nombreDocumento = $this->resolverNombreDocumento();

        $root = $this->xmlDocument->createElement($nombreDocumento);
        $root->setAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $root->setAttribute('xsi:noNamespaceSchemaLocation', "{$nombreDocumento}.xsd");
        $this->xmlDocument->appendChild($root);

        $root->appendChild($this->buildHeader());

        if ($this->factura->detalles->isEmpty()) {
            throw new Exception("La factura #{$this->factura->facnro} no tiene detalles; el XML sería inválido.");
        }

        foreach ($this->factura->detalles as $item) {
            $root->appendChild($this->buildDetail($item));
        }

        $this->validarContraXsd($nombreDocumento);

        return $this->xmlDocument->saveXML();
    }

    /**
     * Valida el XML contra el XSD oficial del SIAT solo si el archivo existe
     * en storage/siat/{nombreDocumento}.xsd.
     */
    protected function validarContraXsd(?string $nombreDocumento = null): void
    {
        $nombreDocumento ??= $this->resolverNombreDocumento();
        $xsdPath = storage_path("siat/{$nombreDocumento}.xsd");

        if (!is_file($xsdPath)) {
            return;
        }

        libxml_use_internal_errors(true);
        libxml_clear_errors();

        $valido = $this->xmlDocument->schemaValidate($xsdPath);

        if (!$valido) {
            $errores = collect(libxml_get_errors())->map(fn ($e) => trim($e->message))->implode(' | ');
            libxml_clear_errors();
            throw new Exception("El XML de la factura #{$this->factura->facnro} no cumple el XSD del SIAT: {$errores}");
        }

        libxml_clear_errors();
    }

    /**
     * Nodo <cabecera>. Orden estricto según XSD.
     */
    protected function buildHeader(): DOMElement
    {
        $header = $this->xmlDocument->createElement('cabecera');
        $e = $this->emisor;
        $f = $this->factura;
        $sector = $this->resolverSector();

        // --- Emisor (de la tabla emisores) ---
        $this->appendText($header, 'nitEmisor', (string) $e->eminit);
        $this->appendText($header, 'razonSocialEmisor', $e->emirazsoc);
        $this->appendText($header, 'municipio', $e->emimun);
        $this->appendText($header, 'telefono', (string) ($e->emitel ?? ''));
        $this->appendText($header, 'numeroFactura', (string) $f->facnro);
        $this->appendText($header, 'cuf', $this->generateCuf());
        $this->appendText($header, 'cufd', $this->cufdCode);
        $this->appendText($header, 'codigoSucursal', (string) $f->facsuc);
        $this->appendText($header, 'direccion', $e->emidir);

        // Punto de venta: nil si es 0 (casa matriz).
        if ((int) $f->facpdv === 0) {
            $this->appendNil($header, 'codigoPuntoVenta');
        } else {
            $this->appendText($header, 'codigoPuntoVenta', (string) $f->facpdv);
        }

        $this->appendText($header, 'fechaEmision', $this->issuedAt->format('Y-m-d\TH:i:s.v'));

        // --- Comprador (de la factura, congelado) ---
        $this->appendText($header, 'nombreRazonSocial', $f->facnomrazon);
        $this->appendText($header, 'codigoTipoDocumentoIdentidad', (string) $f->factipodoc);
        $this->appendText($header, 'numeroDocumento', $f->facnumdoc);

        if (!empty($f->faccompl)) {
            $this->appendText($header, 'complemento', $f->faccompl);
        } else {
            $this->appendNil($header, 'complemento');
        }

        // codigoCliente = documento del comprador (confirmado con facturas reales).
        $this->appendText($header, 'codigoCliente', $f->facnumdoc);

        // --- Campos específicos de Sector 16 (Hoteles) ---
        if ($sector === Factura::SECTOR_HOTELES) {
            $this->appendCabeceraHotel($header, $f);
        }

        // --- Pago ---
        $this->appendText($header, 'codigoMetodoPago', (string) $f->facmetpag);

        if ((int) $f->facmetpag === 2 && !empty($f->facnrotarj)) {
            $this->appendText($header, 'numeroTarjeta', $f->facnrotarj);
        } else {
            $this->appendNil($header, 'numeroTarjeta');
        }

        // --- Montos ---
        $tipoCambio = (float) $f->factipocambio;
        if ($tipoCambio <= 0) {
            $tipoCambio = 1.0;
        }

        $this->appendText($header, 'montoTotal', $this->money($f->facmonto));
        $this->appendText($header, 'montoTotalSujetoIva', $this->money($f->facmontoiva));
        $this->appendText($header, 'codigoMoneda', (string) ($f->faccodmon ?: 1));
        $this->appendText($header, 'tipoCambio', $this->money($tipoCambio));
        $this->appendText($header, 'montoTotalMoneda', $this->money((float) $f->facmonto / $tipoCambio));

        if (!empty($f->facmontogiftcard) && $f->facmontogiftcard > 0) {
            $this->appendText($header, 'montoGiftCard', $this->money($f->facmontogiftcard));
        } else {
            $this->appendNil($header, 'montoGiftCard');
        }

        $this->appendText($header, 'descuentoAdicional', $this->money($f->facdesc ?? 0));
        $this->appendText($header, 'codigoExcepcion', '0');

        if ($this->cafc !== null) {
            $this->appendText($header, 'cafc', $this->cafc);
        } else {
            $this->appendNil($header, 'cafc');
        }

        $this->appendText($header, 'leyenda', $this->leyenda);

        // Usuario: por ahora la razón social del emisor (la pasarela no tiene operadores aún).
        $this->appendText($header, 'usuario', $e->emirazsoc);
        $this->appendText($header, 'codigoDocumentoSector', (string) $sector);

        return $header;
    }

    protected function appendCabeceraHotel(DOMElement $header, Factura $f): void
    {
        $this->appendOptionalText($header, 'cantidadHuespedes', $f->faccanthuesp ?? null);
        $this->appendOptionalText($header, 'cantidadHabitaciones', $f->faccanthab ?? null);
        $this->appendOptionalText($header, 'cantidadMayores', $f->faccantmay ?? null);
        $this->appendOptionalText($header, 'cantidadMenores', $f->faccantmen ?? null);

        if (!empty($f->facfchingreso)) {
            $fechaIngreso = Carbon::parse($f->facfchingreso)->format('Y-m-d\TH:i:s.v');
            $this->appendText($header, 'fechaIngresoHospedaje', $fechaIngreso);
        } else {
            $this->appendNil($header, 'fechaIngresoHospedaje');
        }
    }

    protected function buildDetail($item): DOMElement
    {
        $detail = $this->xmlDocument->createElement('detalle');

        // Actividad, producto SIN y unidad salen de CADA LÍNEA (factura_detalles).
        $this->appendText($detail, 'actividadEconomica', (string) $item->facdetacteco);
        $this->appendText($detail, 'codigoProductoSin', (string) $item->facdetprodsin);
        $this->appendText($detail, 'codigoProducto', (string) $item->facdetcodprod);
        $this->appendText($detail, 'descripcion', $item->facdetdesc);
        $this->appendText($detail, 'cantidad', $this->money($item->facdetcnt));
        $this->appendText($detail, 'unidadMedida', (string) $item->facdetunimed);
        $this->appendText($detail, 'precioUnitario', $this->money($item->facdetprc));

        if (!empty($item->facdetdscto) && $item->facdetdscto > 0) {
            $this->appendText($detail, 'montoDescuento', $this->money($item->facdetdscto));
        } else {
            $this->appendNil($detail, 'montoDescuento');
        }

        $this->appendText($detail, 'subTotal', $this->money($item->facdetsub));

        if ($this->resolverSector() === Factura::SECTOR_HOTELES) {
            $this->appendOptionalText($detail, 'codigoTipoHabitacion', $item->facdettipohab ?? null);
            $this->appendOptionalText($detail, 'detalleHuespedes', $item->facdetdethuesp ?? null);
        } else {
            $this->appendNil($detail, 'numeroSerie');
            $this->appendNil($detail, 'numeroImei');
        }

        return $detail;
    }

    // =========================================================
    // 3. HELPERS
    // =========================================================

    protected function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    protected function appendText(DOMElement $parent, string $tag, string $value): void
    {
        $parent->appendChild(
            $this->xmlDocument->createElement($tag, htmlspecialchars($value, ENT_XML1))
        );
    }

    protected function appendOptionalText(DOMElement $parent, string $tag, mixed $value): void
    {
        if ($value === null || $value === '') {
            $this->appendNil($parent, $tag);
            return;
        }

        $this->appendText($parent, $tag, (string) $value);
    }

    protected function appendNil(DOMElement $parent, string $tag): void
    {
        $node = $this->xmlDocument->createElement($tag);
        $node->setAttribute('xsi:nil', 'true');
        $parent->appendChild($node);
    }

    // =========================================================
    // 4. SALIDA
    // =========================================================

    public function getRawXml(): string
    {
        return $this->buildXml();
    }

    public function getGzipArchive(): string
    {
        return gzencode($this->buildXml(), 9);
    }
}