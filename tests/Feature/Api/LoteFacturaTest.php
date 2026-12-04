<?php

namespace Tests\Feature\Api;

use App\Models\Factura;
use App\Services\EmisionService;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class LoteFacturaTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFacturacion;

    private function itemValido(string $emisorNit, array $overrides = []): array
    {
        return array_merge([
            'emisor_nit'         => $emisorNit,
            'referencia_externa' => 'REF-' . random_int(1000, 99999),
            'metodo_pago'        => 1,
            'cliente'            => [
                'nombre_razon_social' => 'JUAN PEREZ',
                'tipo_documento'      => 1,
                'numero_documento'    => '1234567',
            ],
            'detalle' => [
                [
                    'actividad_economica' => '620000',
                    'codigo_producto_sin' => '83131',
                    'codigo_producto'     => 'P001',
                    'descripcion'         => 'Servicio de hospedaje',
                    'cantidad'            => 1,
                    'unidad_medida'       => 57,
                    'precio_unitario'     => 100.00,
                ],
            ],
        ], $overrides);
    }

    public function test_requiere_autenticacion(): void
    {
        $this->postJson('/api/facturas/lote', ['facturas' => []])
            ->assertUnauthorized();
    }

    public function test_valida_estructura_y_parametros_dinamicos_del_lote(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $this->withToken($apiKey)
            ->postJson('/api/facturas/lote', ['facturas' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['facturas']);

        $this->withToken($apiKey)
            ->postJson('/api/facturas/lote', [
                'facturas' => [
                    $this->itemValido('3327479013', [
                        'codigo_documento_sector' => 0,
                        'tipo_factura_documento'  => 99,
                    ]),
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'facturas.0.codigo_documento_sector',
                'facturas.0.tipo_factura_documento',
            ]);
    }

    public function test_emite_lote_propagando_sector_y_tipo_factura(): void
    {
        [$sistema, $apiKey] = $this->crearSistemaCliente();
        $emisor = $this->crearEmisor(['sisid' => $sistema->sisid]);
        $this->crearPuntoVenta($emisor);

        $facHotel = $this->crearFactura($emisor, [
            'facdocsec'  => Factura::SECTOR_HOTELES,
            'facemision' => Factura::EMISION_ONLINE,
            'factipfac'  => Factura::TIPO_SIN_CREDITO_FISCAL,
            'facsiatest' => Factura::SIAT_ACEPTADA,
        ]);

        $facCompraVenta = $this->crearFactura($emisor, [
            'facdocsec'  => Factura::SECTOR_COMPRA_VENTA,
            'facemision' => Factura::EMISION_OFFLINE,
            'factipfac'  => Factura::TIPO_CON_CREDITO_FISCAL,
            'facsiatest' => Factura::SIAT_OFFLINE,
        ]);

        $this->mock(EmisionService::class, function ($mock) use ($facHotel, $facCompraVenta) {
            $mock->shouldReceive('emitir')
                ->once()
                ->with(
                    Mockery::any(),
                    Mockery::any(),
                    Mockery::on(fn (array $datos) => $datos['codigo_documento_sector'] === Factura::SECTOR_HOTELES
                        && $datos['tipo_factura_documento'] === Factura::TIPO_SIN_CREDITO_FISCAL)
                )
                ->andReturn($facHotel);

            $mock->shouldReceive('emitir')
                ->once()
                ->with(
                    Mockery::any(),
                    Mockery::any(),
                    Mockery::on(fn (array $datos) => $datos['codigo_documento_sector'] === Factura::SECTOR_COMPRA_VENTA
                        && $datos['tipo_factura_documento'] === Factura::TIPO_CON_CREDITO_FISCAL)
                )
                ->andReturn($facCompraVenta);
        });

        $response = $this->withToken($apiKey)->postJson('/api/facturas/lote', [
            'facturas' => [
                $this->itemValido($emisor->eminit, [
                    'referencia_externa'      => 'HOTEL-001',
                    'codigo_documento_sector' => Factura::SECTOR_HOTELES,
                    'tipo_factura_documento'  => Factura::TIPO_SIN_CREDITO_FISCAL,
                ]),
                $this->itemValido($emisor->eminit, [
                    'referencia_externa' => 'CV-001',
                ]),
            ],
        ]);

        $response->assertOk()
            ->assertJson([
                'exito'   => true,
                'resumen' => [
                    'total'      => 2,
                    'aceptadas'  => 1,
                    'offline'    => 1,
                    'rechazadas' => 0,
                    'errores'    => 0,
                ],
            ])
            ->assertJsonPath('resultados.0.factura.codigo_documento_sector', Factura::SECTOR_HOTELES)
            ->assertJsonPath('resultados.0.factura.tipo_factura_documento', Factura::TIPO_SIN_CREDITO_FISCAL)
            ->assertJsonPath('resultados.1.factura.codigo_documento_sector', Factura::SECTOR_COMPRA_VENTA)
            ->assertJsonPath('resultados.1.factura.codigo_emision', Factura::EMISION_OFFLINE);
    }

    public function test_lote_con_fallo_parcial_procesa_el_resto_y_reporta_resumen(): void
    {
        [$sistema, $apiKey] = $this->crearSistemaCliente();
        $emisor = $this->crearEmisor(['sisid' => $sistema->sisid]);
        $this->crearPuntoVenta($emisor);

        $facAceptada = $this->crearFactura($emisor, ['facsiatest' => Factura::SIAT_ACEPTADA]);

        $this->mock(EmisionService::class, function ($mock) use ($facAceptada) {
            $mock->shouldReceive('emitir')->once()->andReturn($facAceptada);
            $mock->shouldReceive('emitir')->once()->andThrow(new Exception('Actividad no habilitada'));
        });

        $response = $this->withToken($apiKey)->postJson('/api/facturas/lote', [
            'facturas' => [
                $this->itemValido($emisor->eminit, ['referencia_externa' => 'OK-1']),
                $this->itemValido('9999999999', ['referencia_externa' => 'NIT-MALO']),
                $this->itemValido($emisor->eminit, ['referencia_externa' => 'ERR-SERVICIO']),
            ],
        ]);

        $response->assertOk()
            ->assertJson([
                'exito'   => true,
                'resumen' => [
                    'total'      => 3,
                    'aceptadas'  => 1,
                    'offline'    => 0,
                    'rechazadas' => 0,
                    'errores'    => 2,
                ],
            ])
            ->assertJsonPath('resultados.0.exito', true)
            ->assertJsonPath('resultados.1.exito', false)
            ->assertJsonPath('resultados.2.exito', false);
    }

    public function test_lote_donde_todas_fallan_devuelve_422(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $response = $this->withToken($apiKey)->postJson('/api/facturas/lote', [
            'facturas' => [
                $this->itemValido('9999999999', ['referencia_externa' => 'FALLO-1']),
            ],
        ]);

        $response->assertUnprocessable()
            ->assertJson([
                'exito'   => false,
                'resumen' => [
                    'total'      => 1,
                    'aceptadas'  => 0,
                    'offline'    => 0,
                    'rechazadas' => 0,
                    'errores'    => 1,
                ],
            ]);
    }
}