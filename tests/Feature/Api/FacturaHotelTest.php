<?php

namespace Tests\Feature\Api;

use App\Models\Factura;
use App\Models\TipoDocumentoSector;
use App\Services\EmisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class FacturaHotelTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFacturacion;

    private function payloadHotel(string $emisorNit, array $overrides = []): array
    {
        return array_merge([
            'emisor_nit'              => $emisorNit,
            'codigo_documento_sector' => Factura::SECTOR_HOTELES,
            'tipo_factura_documento'  => Factura::TIPO_CON_CREDITO_FISCAL,
            'metodo_pago'             => 2,
            'numero_tarjeta'          => '4797000000007896',
            'codigo_excepcion'        => 1,
            'cantidad_huespedes'      => 2,
            'cantidad_habitaciones'   => 1,
            'cantidad_mayores'        => 2,
            'cantidad_menores'        => 0,
            'fecha_ingreso_hospedaje' => '2026-12-07 14:30:00',
            'cliente'                 => [
                'nombre_razon_social' => 'JUAN PEREZ',
                'tipo_documento'      => 1,
                'numero_documento'    => '44864646',
            ],
            'detalle' => [
                [
                    'actividad_economica'    => '551010',
                    'codigo_producto_sin'    => '63111',
                    'codigo_producto'        => 'HAB-101',
                    'codigo_tipo_habitacion' => 1,
                    'descripcion'            => 'Hospedaje habitación matrimonial',
                    'cantidad'               => 1,
                    'unidad_medida'          => 58,
                    'precio_unitario'        => 350.00,
                    'detalle_huespedes'      => [
                        [
                            'nombreHuesped'           => 'Juan Perez',
                            'documentoIdentificacion' => '44864646',
                            'codigoPais'              => '1',
                        ],
                    ],
                ],
                [
                    'actividad_economica' => '551010',
                    'codigo_producto_sin' => '63111',
                    'codigo_producto'     => 'SRV-GYM',
                    'descripcion'         => 'Servicio de gimnasio',
                    'cantidad'            => 1,
                    'unidad_medida'       => 58,
                    'precio_unitario'     => 50.00,
                ],
            ],
        ], $overrides);
    }

    public function test_acepta_y_propaga_campos_de_sector_16_hoteles(): void
    {
        [$sistema, $apiKey] = $this->crearSistemaCliente();
        $emisor = $this->crearEmisor(['sisid' => $sistema->sisid]);
        $this->crearPuntoVenta($emisor);

        $facturaEsperada = $this->crearFactura($emisor, [
            'facdocsec'     => Factura::SECTOR_HOTELES,
            'facsiatest'    => Factura::SIAT_ACEPTADA,
            'faccanthuesp'  => 2,
            'faccanthab'    => 1,
            'faccantmay'    => 2,
            'faccantmen'    => 0,
            'facfchingreso' => '2026-12-07 14:30:00',
        ]);

        $this->mock(EmisionService::class, function ($mock) use ($facturaEsperada) {
            $mock->shouldReceive('emitir')
                ->once()
                ->with(
                    Mockery::any(),
                    Mockery::any(),
                    Mockery::on(function (array $datos) {
                        return $datos['codigo_documento_sector'] === Factura::SECTOR_HOTELES
                            && $datos['numero_tarjeta'] === '4797000000007896'
                            && $datos['codigo_excepcion'] === 1
                            && $datos['cantidad_huespedes'] === 2
                            && $datos['cantidad_habitaciones'] === 1
                            && $datos['detalle'][0]['codigo_tipo_habitacion'] === 1
                            && $datos['detalle'][0]['detalle_huespedes'][0]['nombreHuesped'] === 'Juan Perez';
                    })
                )
                ->andReturn($facturaEsperada);
        });

        $this->withToken($apiKey)
            ->postJson('/api/facturas', $this->payloadHotel($emisor->eminit))
            ->assertCreated()
            ->assertJsonPath('factura.codigo_documento_sector', Factura::SECTOR_HOTELES)
            ->assertJsonPath('factura.hospedaje.cantidad_huespedes', 2)
            ->assertJsonPath('factura.hospedaje.cantidad_habitaciones', 1);
    }

    public function test_rechaza_tarjeta_sin_ofuscar_y_codigo_excepcion_invalido(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $this->withToken($apiKey)
            ->postJson('/api/facturas', $this->payloadHotel('3327479013', [
                'numero_tarjeta'   => '4797123456787896',
                'codigo_excepcion' => 9,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['numero_tarjeta', 'codigo_excepcion']);
    }

    public function test_rechaza_detalle_huespedes_incompleto(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $payload = $this->payloadHotel('3327479013');
        $payload['detalle'][0]['detalle_huespedes'] = [
            ['nombreHuesped' => 'Sin documento ni pais'],
        ];

        $this->withToken($apiKey)
            ->postJson('/api/facturas', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'detalle.0.detalle_huespedes.0.documentoIdentificacion',
                'detalle.0.detalle_huespedes.0.codigoPais',
            ]);
    }

    public function test_rechaza_documento_sector_inexistente_cuando_catalogo_esta_sincronizado(): void
    {
        [$sistema, $apiKey] = $this->crearSistemaCliente();
        $emisor = $this->crearEmisor(['sisid' => $sistema->sisid]);
        $this->crearPuntoVenta($emisor);
        $this->crearCatalogosBasicos($emisor);

        TipoDocumentoSector::create(['tdscod' => 1, 'tdsdesc' => 'FACTURA COMPRA-VENTA']);
        TipoDocumentoSector::create(['tdscod' => 16, 'tdsdesc' => 'FACTURA DE HOTELES']);

        $this->withToken($apiKey)
            ->postJson('/api/facturas', $this->payloadHotel($emisor->eminit, [
                'codigo_documento_sector' => 99,
            ]))
            ->assertUnprocessable()
            ->assertJsonFragment(['exito' => false]);
    }
}