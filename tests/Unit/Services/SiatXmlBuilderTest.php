<?php

namespace Tests\Unit\Services;

use App\Models\Emisor;
use App\Models\Factura;
use App\Models\FacturaDetalle;
use App\Models\Leyenda;
use App\Services\SiatXmlBuilder;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiatXmlBuilderTest extends TestCase
{
    use RefreshDatabase;

    private function emisorDePrueba(array $overrides = []): Emisor
    {
        $emisor = new Emisor(array_merge([
            'eminit'    => '3327479013',
            'emirazsoc' => 'EMISOR DE PRUEBA',
            'emimun'    => 'La Paz',
            'emidir'    => 'Calle Falsa 123',
            'emitel'    => '70000000',
            'emisis'    => 'SISTEMATEST',
            'emisuc'    => 0,
            'emipdv'    => 0,
            'emimod'    => 2,
            'emiamb'    => 2,
        ], $overrides));
        $emisor->emiid = 1;

        return $emisor;
    }

    private function facturaDePrueba(array $overrides = []): Factura
    {
        $factura = new Factura(array_merge([
            'facsuc'      => 0,
            'facpdv'      => 0,
            'facnro'      => 42,
            'facdocsec'   => Factura::SECTOR_COMPRA_VENTA,
            'facemision'  => Factura::EMISION_ONLINE,
            'factipfac'   => Factura::TIPO_CON_CREDITO_FISCAL,
            'fachora'     => now(),
            'facnomrazon' => 'JUAN PEREZ',
            'facnumdoc'   => '123',
            'factipodoc'  => 1,
            'facmetpag'   => 1,
            'facmonto'    => 100.00,
            'facmontoiva' => 100.00,
            'facdesc'     => 0,
        ], $overrides));
        $factura->facid = 1;

        $detalle = new FacturaDetalle([
            'facdetacteco'  => '620000',
            'facdetprodsin' => '83131',
            'facdetcodprod' => 'P001',
            'facdetdesc'    => 'Servicio de prueba',
            'facdetcnt'     => 1,
            'facdetunimed'  => 57,
            'facdetprc'     => 100.00,
            'facdetsub'     => 100.00,
        ]);

        $factura->setRelation('detalles', new Collection([$detalle]));

        return $factura;
    }

    public function test_el_xml_incluye_los_datos_del_emisor_y_la_factura(): void
    {
        $builder = new SiatXmlBuilder($this->facturaDePrueba(), $this->emisorDePrueba(), 'CUFD-DE-PRUEBA', 'CONTROL123');
        $xml = $builder->buildXml();

        $this->assertStringContainsString('<nitEmisor>3327479013</nitEmisor>', $xml);
        $this->assertStringContainsString('<razonSocialEmisor>EMISOR DE PRUEBA</razonSocialEmisor>', $xml);
        $this->assertStringContainsString('<numeroFactura>42</numeroFactura>', $xml);
        $this->assertStringContainsString('<nombreRazonSocial>JUAN PEREZ</nombreRazonSocial>', $xml);
        $this->assertStringContainsString('<montoTotal>100.00</montoTotal>', $xml);
    }

    public function test_el_xml_usa_la_sucursal_y_pdv_de_la_factura_no_del_emisor(): void
    {
        $emisor  = $this->emisorDePrueba();
        $factura = $this->facturaDePrueba(['facsuc' => 1, 'facpdv' => 5]);

        $builder = new SiatXmlBuilder($factura, $emisor, 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertStringContainsString('<codigoSucursal>1</codigoSucursal>', $xml);
        $this->assertStringContainsString('<codigoPuntoVenta>5</codigoPuntoVenta>', $xml);
    }

    public function test_punto_de_venta_cero_se_marca_nil_no_texto_cero(): void
    {
        $builder = new SiatXmlBuilder($this->facturaDePrueba(['facpdv' => 0]), $this->emisorDePrueba(), 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertStringContainsString('<codigoPuntoVenta xsi:nil="true"/>', $xml);
    }

    public function test_sin_detalles_lanza_excepcion(): void
    {
        $factura = $this->facturaDePrueba();
        $factura->setRelation('detalles', new Collection());

        $builder = new SiatXmlBuilder($factura, $this->emisorDePrueba(), 'CUFD', 'CONTROL');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('no tiene detalles');
        $builder->buildXml();
    }

    public function test_el_cuf_generado_coincide_con_el_del_nodo_cuf_del_xml(): void
    {
        $builder = new SiatXmlBuilder($this->facturaDePrueba(), $this->emisorDePrueba(), 'CUFD', 'CONTROLXYZ');
        $xml = $builder->buildXml();
        $cuf = $builder->generateCuf();

        $this->assertStringContainsString("<cuf>{$cuf}</cuf>", $xml);
        $this->assertStringEndsWith('CONTROLXYZ', $cuf);
    }

    public function test_caracteres_especiales_en_la_razon_social_se_escapan(): void
    {
        $factura = $this->facturaDePrueba(['facnomrazon' => 'JUAN & PEREZ <SRL>']);
        $builder = new SiatXmlBuilder($factura, $this->emisorDePrueba(), 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertStringNotContainsString('JUAN & PEREZ <SRL>', $xml);
        $this->assertStringContainsString('JUAN &amp; PEREZ &lt;SRL&gt;', $xml);
    }

    public function test_usa_la_leyenda_del_catalogo_real_para_la_actividad_de_la_factura(): void
    {
        Leyenda::create(['leyactcod' => '620000', 'leydesc' => 'Leyenda real de prueba para 620000']);

        $builder = new SiatXmlBuilder($this->facturaDePrueba(), $this->emisorDePrueba(), 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertSame('Leyenda real de prueba para 620000', $builder->getLeyendaUsada());
        $this->assertStringContainsString('<leyenda>Leyenda real de prueba para 620000</leyenda>', $xml);
    }

    public function test_sin_leyenda_en_el_catalogo_cae_al_texto_de_config(): void
    {
        $builder = new SiatXmlBuilder($this->facturaDePrueba(), $this->emisorDePrueba(), 'CUFD', 'CONTROL');

        $this->assertSame(config('siat.leyenda_defecto'), $builder->getLeyendaUsada());
    }

    public function test_la_leyenda_se_mantiene_igual_entre_llamadas_a_buildxml(): void
    {
        Leyenda::create(['leyactcod' => '620000', 'leydesc' => 'Leyenda A']);
        Leyenda::create(['leyactcod' => '620000', 'leydesc' => 'Leyenda B']);
        Leyenda::create(['leyactcod' => '620000', 'leydesc' => 'Leyenda C']);

        $builder = new SiatXmlBuilder($this->facturaDePrueba(), $this->emisorDePrueba(), 'CUFD', 'CONTROL');

        $primeraLlamada = $builder->buildXml();
        $segundaLlamada = $builder->buildXml();

        $this->assertSame($primeraLlamada, $segundaLlamada);
    }

    public function test_sector_1_compra_venta_genera_raiz_y_nodos_esperados(): void
    {
        $builder = new SiatXmlBuilder($this->facturaDePrueba(), $this->emisorDePrueba(), 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertStringContainsString('<facturaComputarizadaCompraVenta', $xml);
        $this->assertStringContainsString('facturaComputarizadaCompraVenta.xsd', $xml);
        $this->assertStringContainsString('<codigoDocumentoSector>1</codigoDocumentoSector>', $xml);
        $this->assertStringContainsString('<numeroSerie xsi:nil="true"/>', $xml);
        $this->assertStringContainsString('<numeroImei xsi:nil="true"/>', $xml);
    }

    public function test_sector_16_hoteles_genera_raiz_y_nodos_especificos(): void
    {
        $factura = $this->facturaDePrueba([
            'facdocsec'     => Factura::SECTOR_HOTELES,
            'faccanthuesp'  => 2,
            'faccanthab'    => 1,
            'faccantmay'    => 2,
            'faccantmen'    => 0,
            'facfchingreso' => Carbon::parse('2026-12-07 14:30:00'),
        ]);

        $detalle = $factura->detalles->first();
        $detalle->facdettipohab  = 1;
        $detalle->facdetdethuesp = [
            [
                'nombreHuesped'           => 'Juan Perez',
                'documentoIdentificacion' => '44864646',
                'codigoPais'              => '1',
            ],
        ];

        $builder = new SiatXmlBuilder($factura, $this->emisorDePrueba(), 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertStringContainsString('<facturaComputarizadaHotel', $xml);
        $this->assertStringContainsString('facturaComputarizadaHotel.xsd', $xml);
        $this->assertStringContainsString('<codigoDocumentoSector>16</codigoDocumentoSector>', $xml);
        $this->assertStringContainsString('<cantidadHuespedes>2</cantidadHuespedes>', $xml);
        $this->assertStringContainsString('<cantidadHabitaciones>1</cantidadHabitaciones>', $xml);
        $this->assertStringContainsString('<cantidadMayores>2</cantidadMayores>', $xml);
        $this->assertStringContainsString('<cantidadMenores>0</cantidadMenores>', $xml);
        $this->assertStringContainsString('<fechaIngresoHospedaje>2026-12-07T14:30:00.000</fechaIngresoHospedaje>', $xml);
        $this->assertStringContainsString('<codigoTipoHabitacion>1</codigoTipoHabitacion>', $xml);
        $this->assertStringContainsString(
            '<detalleHuespedes>[{"nombreHuesped":"Juan Perez","documentoIdentificacion":"44864646","codigoPais":"1"}]</detalleHuespedes>',
            $xml
        );
        $this->assertStringNotContainsString('<numeroSerie', $xml);
        $this->assertStringNotContainsString('<numeroImei', $xml);

        // Orden estricto del XSD en <detalle>: codigoProducto -> codigoTipoHabitacion -> descripcion -> subTotal -> detalleHuespedes
        $posCodigoProd  = strpos($xml, '<codigoProducto>');
        $posTipoHab     = strpos($xml, '<codigoTipoHabitacion>');
        $posDescripcion = strpos($xml, '<descripcion>');
        $posSubTotal    = strpos($xml, '<subTotal>');
        $posHuespedes   = strpos($xml, '<detalleHuespedes>');

        $this->assertTrue($posCodigoProd < $posTipoHab && $posTipoHab < $posDescripcion);
        $this->assertTrue($posSubTotal < $posHuespedes);
    }

    public function test_modalidad_electronica_usa_prefijo_factura_electronica(): void
    {
        $emisor  = $this->emisorDePrueba(['emimod' => 1]);
        $factura = $this->facturaDePrueba(['facdocsec' => Factura::SECTOR_HOTELES]);

        $builder = new SiatXmlBuilder($factura, $emisor, 'CUFD', 'CONTROL');
        $xml = $builder->buildXml();

        $this->assertStringContainsString('<facturaElectronicaHotel', $xml);
        $this->assertStringContainsString('facturaElectronicaHotel.xsd', $xml);
    }

    public function test_el_cuf_cambia_segun_sector_emision_y_tipo_factura(): void
    {
        $fecha  = Carbon::parse('2026-12-04 12:00:00');
        $emisor = $this->emisorDePrueba();

        $cufBase = (new SiatXmlBuilder(
            $this->facturaDePrueba(['fachora' => $fecha]),
            $emisor,
            'CUFD',
            'CTRL1',
            SiatXmlBuilder::EMISION_ONLINE
        ))->generateCuf();

        $cufSector16 = (new SiatXmlBuilder(
            $this->facturaDePrueba(['fachora' => $fecha, 'facdocsec' => Factura::SECTOR_HOTELES]),
            $emisor,
            'CUFD',
            'CTRL1',
            SiatXmlBuilder::EMISION_ONLINE
        ))->generateCuf();

        $cufOffline = (new SiatXmlBuilder(
            $this->facturaDePrueba(['fachora' => $fecha]),
            $emisor,
            'CUFD',
            'CTRL1',
            SiatXmlBuilder::EMISION_OFFLINE
        ))->generateCuf();

        $cufSinCredito = (new SiatXmlBuilder(
            $this->facturaDePrueba(['fachora' => $fecha, 'factipfac' => Factura::TIPO_SIN_CREDITO_FISCAL]),
            $emisor,
            'CUFD',
            'CTRL1',
            SiatXmlBuilder::EMISION_ONLINE
        ))->generateCuf();

        $this->assertNotSame($cufBase, $cufSector16);
        $this->assertNotSame($cufBase, $cufOffline);
        $this->assertNotSame($cufBase, $cufSinCredito);
    }

    public function test_reutiliza_facleyenda_existente_al_reconstruir_en_offline(): void
    {
        Leyenda::create(['leyactcod' => '620000', 'leydesc' => 'Otra leyenda del catalogo']);

        $factura = $this->facturaDePrueba([
            'facleyenda' => 'Leyenda congelada en intento online',
        ]);

        $builder = new SiatXmlBuilder(
            $factura,
            $this->emisorDePrueba(),
            'CUFD',
            'CONTROL',
            SiatXmlBuilder::EMISION_OFFLINE
        );
        $xml = $builder->buildXml();

        $this->assertSame('Leyenda congelada en intento online', $builder->getLeyendaUsada());
        $this->assertStringContainsString('<leyenda>Leyenda congelada en intento online</leyenda>', $xml);
    }
}