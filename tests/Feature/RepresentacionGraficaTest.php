<?php

namespace Tests\Feature;

use App\Models\Factura;
use App\Models\FacturaDetalle;
use App\Models\UnidadMedida;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

/**
 * GET /factura/ver/{cuf} — vista pública de la Representación Gráfica
 * (Art. 26.I.b de la RND 102100000011).
 */
class RepresentacionGraficaTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFacturacion;

    public function test_muestra_la_factura_por_cuf(): void
    {
        $emisor  = $this->crearEmisor();
        $factura = $this->crearFactura($emisor, ['faccuf' => 'CUF-DE-PRUEBA-VISTA']);
        FacturaDetalle::create([
            'facid'         => $factura->facid,
            'facdetacteco'  => '620000',
            'facdetprodsin' => '83131',
            'facdetcodprod' => 'P001',
            'facdetdesc'    => 'Servicio de prueba',
            'facdetcnt'     => 1,
            'facdetunimed'  => 57,
            'facdetprc'     => 100,
            'facdetsub'     => 100,
        ]);

        $response = $this->get('/factura/ver/CUF-DE-PRUEBA-VISTA');

        $response->assertOk();
        $response->assertSee($factura->facnro);
        $response->assertSee('CUF-DE-PRUEBA-VISTA');
        $response->assertSee('<svg', false);
    }

    public function test_cuf_inexistente_devuelve_404(): void
    {
        $this->get('/factura/ver/CUF-QUE-NO-EXISTE')->assertNotFound();
    }

    public function test_no_requiere_autenticacion(): void
    {
        $emisor = $this->crearEmisor();
        $this->crearFactura($emisor, ['faccuf' => 'CUF-SIN-AUTH']);

        $this->get('/factura/ver/CUF-SIN-AUTH')->assertOk();
    }

    public function test_factura_anulada_muestra_el_aviso(): void
    {
        $emisor = $this->crearEmisor();
        $this->crearFactura($emisor, [
            'faccuf' => 'CUF-ANULADA',
            'facest' => Factura::ESTADO_ANULADA,
        ]);

        $this->get('/factura/ver/CUF-ANULADA')
            ->assertOk()
            ->assertSee('FACTURA ANULADA');
    }

    public function test_cumple_rnd_oculta_cufd_y_muestra_datos_fiscales_y_literal(): void
    {
        $emisor = $this->crearEmisor();
        UnidadMedida::firstOrCreate(['unicod' => 57], ['unidesc' => 'UNIDAD (SERVICIOS)']);

        $factura = $this->crearFactura($emisor, [
            'faccuf'      => 'CUF-RND-VALIDO',
            'faccufd'     => 'CUFD-INTERNO-NO-PUBLICO',
            'facsuc'      => 0,
            'facmonto'    => 100.00,
            'facmontoiva' => 100.00,
            'factipfac'   => Factura::TIPO_CON_CREDITO_FISCAL,
        ]);

        FacturaDetalle::create([
            'facid'         => $factura->facid,
            'facdetacteco'  => '620000',
            'facdetprodsin' => '83131',
            'facdetcodprod' => 'P001',
            'facdetdesc'    => 'Alojamiento habitacion simple',
            'facdetcnt'     => 1,
            'facdetunimed'  => 57,
            'facdetprc'     => 100,
            'facdetsub'     => 100,
        ]);

        $response = $this->get('/factura/ver/CUF-RND-VALIDO');

        $response->assertOk();
        $response->assertDontSee('CUFD-INTERNO-NO-PUBLICO');
        $response->assertDontSee('CUFD:');
        $response->assertSee('CASA MATRIZ');
        $response->assertSee('(Con Derecho a Crédito Fiscal)');
        $response->assertSee('P001');
        $response->assertSee('UNIDAD (SERVICIOS)');
        $response->assertSee('Son: CIEN 00/100 BOLIVIANOS');
        $response->assertSee('IMPORTE BASE CR&Eacute;DITO FISCAL Bs', false);
    }

    public function test_muestra_sucursal_y_oculta_base_credito_en_factura_sin_credito_fiscal(): void
    {
        $emisor = $this->crearEmisor();
        $this->crearFactura($emisor, [
            'faccuf'    => 'CUF-SUCURSAL-2',
            'facsuc'    => 2,
            'factipfac' => Factura::TIPO_SIN_CREDITO_FISCAL,
        ]);

        $response = $this->get('/factura/ver/CUF-SUCURSAL-2');

        $response->assertOk();
        $response->assertSee('SUCURSAL N° 2');
        $response->assertSee('(Sin Derecho a Crédito Fiscal)');
        $response->assertDontSee('IMPORTE BASE CR&Eacute;DITO FISCAL Bs', false);
    }
}