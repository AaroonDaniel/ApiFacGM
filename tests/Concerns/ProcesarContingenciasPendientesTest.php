<?php

namespace Tests\Unit\Commands;

use App\Models\EventosSignificativo;
use App\Models\Factura;
use App\Models\PaqueteCafc;
use App\Services\ContingenciaService;
use App\Services\SiatService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class ProcesarContingenciasPendientesTest extends TestCase
{
    use RefreshDatabase, InteractsWithFacturacion;

    public function test_reconcilia_eventos_pendientes_verificando_comunicacion_una_sola_vez_por_emisor(): void
    {
        $emisorActivo = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $evento1 = $this->crearEventoSignificativo($emisorActivo, [
            'evesuc' => 0,
            'evepdv' => 0,
            'eveini' => now()->subHour(),
        ]);
        $evento2 = $this->crearEventoSignificativo($emisorActivo, [
            'evesuc' => 0,
            'evepdv' => 1,
            'eveini' => now()->subHour(),
        ]);

        $emisorInactivo = $this->crearEmisor(['eminit' => '4445556661', 'emiest' => false]);
        $this->crearEventoSignificativo($emisorInactivo, [
            'eveini' => now()->subHour(),
        ]);

        $verificaciones = 0;

        $this->app->bind(SiatService::class, function ($app, array $params) use ($emisorActivo, &$verificaciones) {
            $this->assertSame($emisorActivo->emiid, $params['emisor']->emiid);
            $verificaciones++;

            $mock = Mockery::mock(SiatService::class);
            $mock->shouldReceive('verifyCommunication')
                ->once()
                ->andReturn(['success' => true]);

            return $mock;
        });

        $reconciliados = [];
        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldReceive('reconciliar')
            ->twice()
            ->andReturnUsing(function (EventosSignificativo $ev) use (&$reconciliados) {
                $reconciliados[] = $ev->eveid;
                return true;
            });
        $contingencia->shouldNotReceive('validar');
        $contingencia->shouldNotReceive('enviarPaqueteCafc');
        $contingencia->shouldNotReceive('validarCafc');

        $this->app->instance(ContingenciaService::class, $contingencia);

        $this->artisan('siat:procesar-contingencias')->assertExitCode(0);

        $this->assertSame(1, $verificaciones);
        $this->assertEqualsCanonicalizing([$evento1->eveid, $evento2->eveid], $reconciliados);
    }

    public function test_omite_reconciliacion_si_siat_sigue_sin_comunicacion(): void
    {
        $emisor = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $this->crearEventoSignificativo($emisor, ['eveini' => now()->subHour()]);

        $this->app->bind(SiatService::class, function () {
            $mock = Mockery::mock(SiatService::class);
            $mock->shouldReceive('verifyCommunication')
                ->once()
                ->andReturn(['success' => false, 'offline' => true]);

            return $mock;
        });

        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldNotReceive('reconciliar');
        $this->app->instance(ContingenciaService::class, $contingencia);

        $this->artisan('siat:procesar-contingencias')
            ->expectsOutputToContain('sigue sin conexión')
            ->assertExitCode(0);
    }

    public function test_valida_paquetes_normales_y_gestiona_paquetes_cafc_ignorando_emisores_inactivos(): void
    {
        $emisorActivo = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);

        // 1. Paquete offline normal ya enviado, pendiente de validación.
        $eventoNormal = $this->crearEventoSignificativo($emisorActivo, [
            'eveini'       => now()->subHours(2),
            'evefin'       => now()->subHour(),
            'eveest'       => EventosSignificativo::ESTADO_CERRADO,
            'evecodrec'    => 'EV-NORMAL-1',
            'evecodrecpaq' => 'PAQ-NORMAL-1',
        ]);
        $this->crearFactura($emisorActivo, [
            'faceveid'   => $eventoNormal->eveid,
            'facsiatest' => Factura::SIAT_EMPAQUETADA,
            'faccafc'    => null,
        ]);

        // 2. Evento registrado con factura CAFC pendiente de empaquetar + paquete CAFC previo pendiente de validar.
        $eventoCafc = $this->crearEventoSignificativo($emisorActivo, [
            'evepdv'    => 1,
            'eveini'    => now()->subHours(2),
            'evefin'    => now()->subHour(),
            'eveest'    => EventosSignificativo::ESTADO_CERRADO,
            'evecodrec' => 'EV-CAFC-1',
        ]);
        $this->crearFactura($emisorActivo, [
            'facpdv'     => 1,
            'faceveid'   => $eventoCafc->eveid,
            'facsiatest' => Factura::SIAT_OFFLINE,
            'faccafc'    => 'CAFC-001',
        ]);
        $paqueteCafc = PaqueteCafc::create([
            'eveid'       => $eventoCafc->eveid,
            'paqcodrec'   => 'PAQ-CAFC-1',
            'paqcantidad' => 1,
        ]);

        // Emisor inactivo con los mismos escenarios (debe ignorarse por completo).
        $emisorInactivo = $this->crearEmisor(['eminit' => '5556667771', 'emiest' => false]);
        $eventoInactivo = $this->crearEventoSignificativo($emisorInactivo, [
            'eveini'       => now()->subHours(2),
            'evefin'       => now()->subHour(),
            'eveest'       => EventosSignificativo::ESTADO_CERRADO,
            'evecodrec'    => 'EV-INACTIVO',
            'evecodrecpaq' => 'PAQ-INACTIVO',
        ]);
        $this->crearFactura($emisorInactivo, [
            'faceveid'   => $eventoInactivo->eveid,
            'facsiatest' => Factura::SIAT_EMPAQUETADA,
            'faccafc'    => null,
        ]);
        $this->crearFactura($emisorInactivo, [
            'faceveid'   => $eventoInactivo->eveid,
            'facsiatest' => Factura::SIAT_OFFLINE,
            'faccafc'    => 'CAFC-INACTIVO',
        ]);
        PaqueteCafc::create([
            'eveid'       => $eventoInactivo->eveid,
            'paqcodrec'   => 'PAQ-CAFC-INACTIVO',
            'paqcantidad' => 1,
        ]);

        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldNotReceive('reconciliar');
        $contingencia->shouldReceive('validar')
            ->once()
            ->withArgs(fn (EventosSignificativo $ev) => $ev->eveid === $eventoNormal->eveid)
            ->andReturn('accepted');
        $contingencia->shouldReceive('enviarPaqueteCafc')
            ->once()
            ->withArgs(fn (EventosSignificativo $ev) => $ev->eveid === $eventoCafc->eveid)
            ->andReturnTrue();
        $contingencia->shouldReceive('validarCafc')
            ->once()
            ->withArgs(fn (PaqueteCafc $paq) => $paq->paqid === $paqueteCafc->paqid)
            ->andReturn('accepted');

        $this->app->instance(ContingenciaService::class, $contingencia);

        $this->artisan('siat:procesar-contingencias')->assertExitCode(0);
    }
}