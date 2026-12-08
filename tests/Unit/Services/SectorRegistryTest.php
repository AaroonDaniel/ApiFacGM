<?php

namespace Tests\Unit\Services;

use App\Models\Emisor;
use App\Models\Factura;
use App\Models\FacturaDetalle;
use App\Services\Siat\Sectores\AbstractSectorStrategy;
use App\Services\Siat\Sectores\CompraVentaSector;
use App\Services\Siat\Sectores\HotelesSector;
use App\Services\Siat\Sectores\SectorRegistry;
use App\Services\SiatXmlBuilder;
use DOMElement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class SectorRegistryTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFacturacion;

    public function test_resuelve_sectores_registrados_por_defecto(): void
    {
        $this->assertInstanceOf(CompraVentaSector::class, SectorRegistry::resolver(1));
        $this->assertInstanceOf(HotelesSector::class, SectorRegistry::resolver(16));
        $this->assertInstanceOf(CompraVentaSector::class, SectorRegistry::resolver(999));
    }

    public function test_un_sector_nuevo_registrado_en_config_genera_xml_sin_tocar_builder(): void
    {
        config()->set('siat.sectores.2', AlquilerStubSector::class);

        $emisor = new Emisor([
            'eminit'    => '3327479013',
            'emirazsoc' => 'INMOBILIARIA TEST',
            'emimun'    => 'La Paz',
            'emidir'    => 'Av. Arce 100',
            'emitel'    => '70000001',
            'emimod'    => Emisor::MODALIDAD_COMPUTARIZADA,
        ]);

        $factura = new Factura([
            'facnro'        => 1,
            'facsuc'        => 0,
            'facpdv'        => 0,
            'facdocsec'     => 2,
            'facemision'    => Factura::EMISION_ONLINE,
            'factipfac'     => Factura::TIPO_CON_CREDITO_FISCAL,
            'facnomrazon'   => 'CARLOS LOPEZ',
            'factipodoc'    => 1,
            'facnumdoc'     => '123456',
            'facmetpag'     => 1,
            'facmonto'      => 1500,
            'facmontoiva'   => 1500,
            'faccodmon'     => 1,
            'factipocambio' => 1,
            'facdatosextra' => ['periodo_facturado' => 'DICIEMBRE 2026'],
        ]);

        $detalle = new FacturaDetalle([
            'facdetacteco'  => '681000',
            'facdetprodsin' => '72111',
            'facdetcodprod' => 'ALQ-01',
            'facdetdesc'    => 'Alquiler oficina',
            'facdetcnt'     => 1,
            'facdetunimed'  => 58,
            'facdetprc'     => 1500,
            'facdetsub'     => 1500,
        ]);
        $factura->setRelation('detalles', collect([$detalle]));

        $xml = (new SiatXmlBuilder($factura, $emisor, 'CUFD', 'CONTROL'))->buildXml();

        $this->assertStringContainsString('<facturaComputarizadaAlquilerBienInmueble', $xml);
        $this->assertStringContainsString('facturaComputarizadaAlquilerBienInmueble.xsd', $xml);
        $this->assertStringContainsString('<periodoFacturado>DICIEMBRE 2026</periodoFacturado>', $xml);
        $this->assertStringContainsString('<codigoDocumentoSector>2</codigoDocumentoSector>', $xml);
    }

    public function test_permite_mismo_numero_de_factura_en_distintos_sectores_del_mismo_pdv(): void
    {
        $emisor = $this->crearEmisor();

        $f1  = $this->crearFactura($emisor, ['facnro' => 1, 'facdocsec' => 1]);
        $f16 = $this->crearFactura($emisor, ['facnro' => 1, 'facdocsec' => 16]);
        $f2  = $this->crearFactura($emisor, ['facnro' => 1, 'facdocsec' => 2]);

        $this->assertCount(3, [$f1->facid, $f16->facid, $f2->facid]);
        $this->assertSame([1, 1, 1], [$f1->facnro, $f16->facnro, $f2->facnro]);
    }
}

class AlquilerStubSector extends AbstractSectorStrategy
{
    public function codigo(): int
    {
        return 2;
    }

    public function sufijoXml(): string
    {
        return 'AlquilerBienInmueble';
    }

    public function agregarNodosCabecera(SiatXmlBuilder $xml, DOMElement $header, Factura $factura): void
    {
        $extra = is_array($factura->facdatosextra) ? $factura->facdatosextra : [];
        $xml->appendOptionalText($header, 'periodoFacturado', $extra['periodo_facturado'] ?? null);
    }
}