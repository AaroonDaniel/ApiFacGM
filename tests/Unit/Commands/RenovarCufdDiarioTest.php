<?php

namespace Tests\Unit\Commands;

use App\Console\Commands\RenovarCufdDiario;
use App\Models\SiatCodigo;
use App\Services\SiatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use RuntimeException;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class RenovarCufdDiarioTest extends TestCase
{
    use RefreshDatabase, InteractsWithFacturacion;

    public function test_sin_puntos_de_venta_activos_termina_en_exito(): void
    {
        $this->artisan('siat:renovar-cufd')
            ->expectsOutputToContain('No hay puntos de venta activos')
            ->assertExitCode(0);
    }

    public function test_renueva_solo_puntos_de_venta_y_emisores_activos_con_margen_de_90_minutos(): void
    {
        $emisorActivo = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $this->crearPuntoVenta($emisorActivo, 0, 0);

        $pvInactivo = $this->crearPuntoVenta($emisorActivo, 0, 1);
        $pvInactivo->update(['pvest' => false]);

        $emisorInactivo = $this->crearEmisor(['eminit' => '4445556661', 'emiest' => false]);
        $this->crearPuntoVenta($emisorInactivo, 0, 0);

        $cufd = new SiatCodigo();
        $cufd->scoven = now()->addHours(24);

        $invocaciones = [];

        $this->app->bind(SiatService::class, function ($app, array $params) use ($cufd, &$invocaciones) {
            $invocaciones[] = [
                'eminit'     => $params['emisor']->eminit,
                'branchCode' => $params['branchCode'],
                'posCode'    => $params['posCode'],
            ];

            $mock = Mockery::mock(SiatService::class);
            $mock->shouldReceive('getActiveCufd')
                ->once()
                ->with(RenovarCufdDiario::MARGEN_RENOVACION_MINUTOS)
                ->andReturn($cufd);

            return $mock;
        });

        $this->artisan('siat:renovar-cufd')
            ->expectsOutputToContain('CUFD vigente hasta')
            ->assertExitCode(0);

        $this->assertCount(1, $invocaciones);
        $this->assertSame('3327479013', $invocaciones[0]['eminit']);
        $this->assertSame(0, $invocaciones[0]['branchCode']);
        $this->assertSame(0, $invocaciones[0]['posCode']);
    }

    public function test_devuelve_fallo_si_un_pdv_falla_pero_continua_con_el_resto(): void
    {
        $emisor = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $this->crearPuntoVenta($emisor, 0, 0);
        $this->crearPuntoVenta($emisor, 0, 1);
        $this->crearPuntoVenta($emisor, 0, 2);

        $cufdValido = new SiatCodigo();
        $cufdValido->scoven = now()->addHours(24);

        $procesados = [];

        $this->app->bind(SiatService::class, function ($app, array $params) use ($cufdValido, &$procesados) {
            $pdv = $params['posCode'];
            $procesados[] = $pdv;

            $mock = Mockery::mock(SiatService::class);

            if ($pdv === 0) {
                $mock->shouldReceive('getActiveCufd')->once()->andReturnNull();
            } elseif ($pdv === 1) {
                $mock->shouldReceive('getActiveCufd')->once()->andThrow(new RuntimeException('Error SOAP simulado'));
            } else {
                $mock->shouldReceive('getActiveCufd')->once()->andReturn($cufdValido);
            }

            return $mock;
        });

        $this->artisan('siat:renovar-cufd')
            ->expectsOutputToContain('no se pudo renovar el CUFD')
            ->expectsOutputToContain('Error SOAP simulado')
            ->expectsOutputToContain('CUFD vigente hasta')
            ->assertExitCode(1);

        $this->assertEqualsCanonicalizing([0, 1, 2], $procesados);
    }
}