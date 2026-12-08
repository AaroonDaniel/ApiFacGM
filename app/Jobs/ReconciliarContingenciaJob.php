<?php

namespace App\Jobs;

use App\Models\Emisor;
use App\Models\EventosSignificativo;
use App\Services\ContingenciaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ReconciliarContingenciaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(
        public int $eventoId,
    ) {}

    public function middleware(): array
    {
        return [(new WithoutOverlapping("reconciliar-evento-{$this->eventoId}"))->expireAfter(180)];
    }

    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(ContingenciaService $contingenciaService): void
    {
        $evento = EventosSignificativo::find($this->eventoId);
        if (!$evento) {
            return;
        }

        $emisor = Emisor::find($evento->emiid);
        if (!$emisor || !$emisor->emiest) {
            return;
        }

        $ok = $contingenciaService->reconciliar($evento, $emisor);

        if (!$ok && EventosSignificativo::necesitaReconciliacionNormal()->whereKey($evento->eveid)->exists()) {
            $intento = max(1, (int) $this->attempts());
            if ($intento < $this->tries) {
                $retraso = $this->backoff()[$intento - 1] ?? 60;
                Log::warning("ReconciliarContingenciaJob: evento {$evento->eveid} no completado en intento {$intento}, reintentando en {$retraso}s.");
                $this->release($retraso);
            }
        }
    }
}