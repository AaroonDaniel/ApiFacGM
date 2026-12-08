<?php

namespace App\Console\Commands;

use App\Models\EventosSignificativo;
use App\Models\Factura;
use App\Models\PaqueteCafc;
use App\Services\ContingenciaService;
use App\Services\SiatService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Corre periódicamente (ver routes/console.php) para reconciliar eventos
 * pendientes, validar paquetes enviados y gestionar paquetes CAFC sin
 * depender de que llegue una factura nueva.
 */
class ProcesarContingenciasPendientes extends Command
{
    protected $signature = 'siat:procesar-contingencias';

    protected $description = 'Reconcilia eventos significativos pendientes y valida paquetes offline ya enviados, para todos los emisores.';

    public function handle(ContingenciaService $contingencia): int
    {
        $this->reconciliarPendientes($contingencia);
        $this->validarPaquetesEnviados($contingencia);
        $this->enviarPaquetesCafcPendientes($contingencia);
        $this->validarPaquetesCafcEnviados($contingencia);

        return self::SUCCESS;
    }

    private function reconciliarPendientes(ContingenciaService $contingencia): void
    {
        $eventos = EventosSignificativo::necesitaReconciliacionNormal()
            ->with('emisor')
            ->get();

        $comunicacionPorEmisor = [];

        foreach ($eventos as $evento) {
            $emisor = $evento->emisor;
            if (!$emisor || !$emisor->emiest) {
                continue;
            }

            if ($evento->excedioPlazoEnvioPaquete()) {
                Log::critical("Emisor {$emisor->eminit}: evento {$evento->eveid} superó las "
                    . EventosSignificativo::LIMITE_HORAS_ENVIO_PAQUETE . "h para terminar de enviar el "
                    . "paquete offline (cerrado el {$evento->evefin}) — requiere intervención manual.");
            }

            if (!array_key_exists($emisor->emiid, $comunicacionPorEmisor)) {
                $siat = app()->makeWith(SiatService::class, [
                    'emisor'     => $emisor,
                    'branchCode' => $evento->evesuc,
                    'posCode'    => $evento->evepdv,
                ]);
                $comunicacion = $siat->verifyCommunication();
                $comunicacionPorEmisor[$emisor->emiid] = (bool) ($comunicacion['success'] ?? false);
            }

            if (!$comunicacionPorEmisor[$emisor->emiid]) {
                $this->line("Emisor {$emisor->eminit}: evento {$evento->eveid} sigue sin conexión, se omite.");
                continue;
            }

            $this->info("Emisor {$emisor->eminit}: reconciliando evento {$evento->eveid}...");
            try {
                $ok = $contingencia->reconciliar($evento, $emisor);
                if ($ok) {
                    $this->info('  OK.');
                } else {
                    $this->error('  No se completó — revisar storage/logs/laravel.log para el motivo exacto.');
                }
            } catch (Throwable $e) {
                Log::error("siat:procesar-contingencias reconciliar evento {$evento->eveid} falló: " . $e->getMessage());
                $this->error('  Falló: ' . $e->getMessage());
            }
        }
    }

    private function validarPaquetesEnviados(ContingenciaService $contingencia): void
    {
        $eventos = EventosSignificativo::whereNotNull('evecodrecpaq')
            ->whereHas('facturas', fn ($q) => $q->where('facsiatest', Factura::SIAT_EMPAQUETADA)->whereNull('faccafc'))
            ->with('emisor')
            ->get();

        foreach ($eventos as $evento) {
            $emisor = $evento->emisor;
            if (!$emisor || !$emisor->emiest) {
                continue;
            }

            $this->info("Emisor {$emisor->eminit}: validando paquete del evento {$evento->eveid}...");
            try {
                $status = $contingencia->validar($evento, $emisor);
                $this->info("  Estado: {$status}");
            } catch (Throwable $e) {
                Log::error("siat:procesar-contingencias validar evento {$evento->eveid} falló: " . $e->getMessage());
                $this->error('  Falló: ' . $e->getMessage());
            }
        }
    }

    private function enviarPaquetesCafcPendientes(ContingenciaService $contingencia): void
    {
        $eventos = EventosSignificativo::whereNotNull('evecodrec')
            ->whereHas('facturas', fn ($q) => $q->where('facsiatest', Factura::SIAT_OFFLINE)->whereNotNull('faccafc'))
            ->with('emisor')
            ->get();

        foreach ($eventos as $evento) {
            $emisor = $evento->emisor;
            if (!$emisor || !$emisor->emiest) {
                continue;
            }

            if ($evento->excedioPlazoEnvioCafc()) {
                Log::critical("Emisor {$emisor->eminit}: evento {$evento->eveid} superó las "
                    . EventosSignificativo::LIMITE_HORAS_ENVIO_CAFC . "h para terminar de enviar el "
                    . "paquete CAFC (cerrado el {$evento->evefin}) — requiere intervención manual.");
            }

            $this->info("Emisor {$emisor->eminit}: enviando paquete CAFC del evento {$evento->eveid}...");
            try {
                $ok = $contingencia->enviarPaqueteCafc($evento, $emisor);
                $this->info($ok ? '  OK.' : '  No se completó — revisar storage/logs/laravel.log.');
            } catch (Throwable $e) {
                Log::error("siat:procesar-contingencias enviarPaqueteCafc evento {$evento->eveid} falló: " . $e->getMessage());
                $this->error('  Falló: ' . $e->getMessage());
            }
        }
    }

    private function validarPaquetesCafcEnviados(ContingenciaService $contingencia): void
    {
        $paquetes = PaqueteCafc::pendienteDeValidar()->with('evento.emisor')->get();

        foreach ($paquetes as $paqueteCafc) {
            $emisor = $paqueteCafc->evento?->emisor;
            if (!$emisor || !$emisor->emiest) {
                continue;
            }

            $this->info("Emisor {$emisor->eminit}: validando paquete CAFC #{$paqueteCafc->paqid} (evento {$paqueteCafc->eveid})...");
            try {
                $status = $contingencia->validarCafc($paqueteCafc, $emisor);
                $this->info("  Estado: {$status}");
            } catch (Throwable $e) {
                Log::error("siat:procesar-contingencias validarCafc paquete {$paqueteCafc->paqid} falló: " . $e->getMessage());
                $this->error('  Falló: ' . $e->getMessage());
            }
        }
    }
}