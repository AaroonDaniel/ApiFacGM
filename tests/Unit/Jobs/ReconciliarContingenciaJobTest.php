<?php

namespace Tests\Unit\Jobs;

use App\Jobs\ReconciliarContingenciaJob;
use App\Models\Emisor;
use App\Models\EventosSignificativo;
use App\Services\ContingenciaService;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Mockery;
use Tests\Concerns\InteractsWithFacturacion;
use Tests\TestCase;

class ReconciliarContingenciaJobTest extends TestCase
{
    use RefreshDatabase, InteractsWithFacturacion;

    public function test_no_hace_nada_si_el_evento_no_existe(): void
    {
        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldNotReceive('reconciliar');

        (new ReconciliarContingenciaJob(999999))->handle($contingencia);
    }

    public function test_ignora_evento_de_emisor_inactivo(): void
    {
        $emisor = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => false]);
        $evento = $this->crearEventoSignificativo($emisor, ['eveini' => now()->subHour()]);

        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldNotReceive('reconciliar');

        (new ReconciliarContingenciaJob($evento->eveid))->handle($contingencia);
    }

    public function test_reconcilia_evento_de_emisor_activo_sin_reencolar_cuando_tiene_exito(): void
    {
        $emisor = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $evento = $this->crearEventoSignificativo($emisor, ['eveini' => now()->subHour()]);

        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldReceive('reconciliar')
            ->once()
            ->withArgs(fn (EventosSignificativo $ev, Emisor $em) => $ev->eveid === $evento->eveid && $em->emiid === $emisor->emiid)
            ->andReturnTrue();

        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldNotReceive('release');

        $job = new ReconciliarContingenciaJob($evento->eveid);
        $job->setJob($queueJob);
        $job->handle($contingencia);
    }

    public function test_libera_con_backoff_cuando_reconciliacion_falla_y_sigue_pendiente(): void
    {
        $emisor = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $evento = $this->crearEventoSignificativo($emisor, ['eveini' => now()->subHour()]);

        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldReceive('reconciliar')->once()->andReturnFalse();

        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(1);
        $queueJob->shouldReceive('release')->once()->with(10);

        $job = new ReconciliarContingenciaJob($evento->eveid);
        $job->setJob($queueJob);
        $job->handle($contingencia);
    }

    public function test_no_vuelve_a_liberar_en_el_ultimo_intento(): void
    {
        $emisor = $this->crearEmisor(['eminit' => '3327479013', 'emiest' => true]);
        $evento = $this->crearEventoSignificativo($emisor, ['eveini' => now()->subHour()]);

        $contingencia = Mockery::mock(ContingenciaService::class);
        $contingencia->shouldReceive('reconciliar')->once()->andReturnFalse();

        $queueJob = Mockery::mock(QueueJob::class);
        $queueJob->shouldReceive('attempts')->andReturn(3);
        $queueJob->shouldNotReceive('release');

        $job = new ReconciliarContingenciaJob($evento->eveid);
        $job->setJob($queueJob);
        $job->handle($contingencia);
    }

    public function test_configura_middleware_without_overlapping(): void
    {
        $job = new ReconciliarContingenciaJob(42);
        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
    }
}