<?php

namespace App\Console\Commands;

use App\Models\PuntoVenta;
use App\Services\SiatService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Renueva proactivamente el CUFD (vigencia ~24h) de cada punto de venta
 * activo con 90 minutos de anticipación (el cron corre cada hora), para que
 * ninguna factura en vivo pague el costo de renovación al filo del vencimiento.
 */
class RenovarCufdDiario extends Command
{
    public const MARGEN_RENOVACION_MINUTOS = 90;

    protected $signature = 'siat:renovar-cufd';

    protected $description = 'Renueva el CUFD de cada punto de venta activo, para todos los emisores.';

    public function handle(): int
    {
        $puntosVenta = PuntoVenta::where('pvest', true)
            ->whereHas('emisor', fn ($q) => $q->where('emiest', true))
            ->with('emisor')
            ->get();

        if ($puntosVenta->isEmpty()) {
            $this->warn('No hay puntos de venta activos; nada que renovar.');
            return self::SUCCESS;
        }

        $fallos = 0;

        foreach ($puntosVenta as $pv) {
            $emisor = $pv->emisor;
            $siat   = app()->makeWith(SiatService::class, [
                'emisor'     => $emisor,
                'branchCode' => $pv->pvsuc,
                'posCode'    => $pv->pvpdv,
            ]);

            try {
                $cufd = $siat->getActiveCufd(self::MARGEN_RENOVACION_MINUTOS);
                if ($cufd) {
                    $this->info("Emisor {$emisor->eminit} (suc {$pv->pvsuc}, PDV {$pv->pvpdv}): CUFD vigente hasta {$cufd->scoven}.");
                } else {
                    $fallos++;
                    $mensaje = "Emisor {$emisor->eminit} (suc {$pv->pvsuc}, PDV {$pv->pvpdv}): no se pudo renovar el CUFD.";
                    Log::error($mensaje);
                    $this->error("{$mensaje} Ver storage/logs/laravel.log.");
                }
            } catch (Throwable $e) {
                $fallos++;
                Log::error("siat:renovar-cufd falló para emisor {$emisor->eminit} (suc {$pv->pvsuc}, PDV {$pv->pvpdv}): " . $e->getMessage());
                $this->error("Emisor {$emisor->eminit} (suc {$pv->pvsuc}, PDV {$pv->pvpdv}): falló — " . $e->getMessage());
            }
        }

        return $fallos > 0 ? self::FAILURE : self::SUCCESS;
    }
}