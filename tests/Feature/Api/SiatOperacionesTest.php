<?php

namespace Tests\Feature\Api;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class SiatOperacionesTest extends TestCase
{
    use RefreshDatabase;
    use InteractsWithFacturacion;

    public function test_verificar_nit_requiere_autenticacion(): void
    {
        $this->postJson('/api/siat/verificar-nit', [
            'emisor_nit'    => '3327479013',
            'nit_verificar' => '3327479013',
        ])->assertStatus(401);
    }

    public function test_verificar_nit_valida_campos_obligatorios(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $this->withHeader('Authorization', "Bearer {$apiKey}")
            ->postJson('/api/siat/verificar-nit', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['emisor_nit', 'nit_verificar']);
    }

    public function test_registrar_punto_venta_valida_tipo_valido(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $this->withHeader('Authorization', "Bearer {$apiKey}")
            ->postJson('/api/siat/puntos-venta', [
                'emisor_nit'              => '3327479013',
                'codigo_tipo_punto_venta' => 99,
                'nombre'                  => 'CAJA 1',
                'descripcion'             => 'Caja principal',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['codigo_tipo_punto_venta']);
    }

    public function test_cerrar_punto_venta_no_permite_codigo_cero(): void
    {
        [, $apiKey] = $this->crearSistemaCliente();

        $this->withHeader('Authorization', "Bearer {$apiKey}")
            ->postJson('/api/siat/puntos-venta/cerrar', [
                'emisor_nit'         => '3327479013',
                'codigo_punto_venta' => 0,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['codigo_punto_venta']);
    }
}