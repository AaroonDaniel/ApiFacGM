<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\EventoSignificativoController;
use App\Http\Controllers\Api\FacturaController;
use App\Jobs\SincronizarCatalogosSiatJob;

Route::middleware(['throttle:60,1', 'sistema.auth', 'throttle:sistema'])->group(function () {
    Route::post('/facturas', [FacturaController::class, 'store']);
    Route::post('/facturas/lote', [FacturaController::class, 'lote']);
    Route::post('/facturas/cafc', [FacturaController::class, 'cafc']);
    Route::get('/facturas/{factura}', [FacturaController::class, 'show']);
    Route::get('/facturas/{factura}/estado-siat', [FacturaController::class, 'verificarEstado']);
    Route::post('/facturas/{factura}/anular', [FacturaController::class, 'anular']);
    Route::post('/facturas/{factura}/revertir-anulacion', [FacturaController::class, 'revertirAnulacion']);

    Route::post('/eventos-significativos', [EventoSignificativoController::class, 'store']);
    Route::post('/eventos-significativos/{evento}/reconciliar', [EventoSignificativoController::class, 'reconciliar']);
    Route::post('/eventos-significativos/{evento}/validar', [EventoSignificativoController::class, 'validar']);
    Route::post('/eventos-significativos/{evento}/paquete-cafc', [EventoSignificativoController::class, 'enviarPaqueteCafc']);
    Route::post('/paquetes-cafc/{paqueteCafc}/validar', [EventoSignificativoController::class, 'validarPaqueteCafc']);

    Route::post('/catalogos/sincronizar', function () {
        SincronizarCatalogosSiatJob::dispatch();

        return response()->json([
            'exito'   => true,
            'mensaje' => 'Sincronización de catálogos SIAT encolada correctamente.',
        ], 202);
    });
});