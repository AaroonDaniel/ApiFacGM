<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\CatalogoController;
use App\Http\Controllers\Api\EventoSignificativoController;
use App\Http\Controllers\Api\FacturaController;

Route::middleware(['throttle:60,1', 'sistema.auth', 'throttle:sistema'])->group(function () {
    Route::post('/facturas', [FacturaController::class, 'store']);
    Route::post('/facturas/lote', [FacturaController::class, 'lote']);
    Route::post('/facturas/cafc', [FacturaController::class, 'cafc']);
    Route::get('/facturas/{factura}', [FacturaController::class, 'show'])->whereNumber('factura');
    Route::get('/facturas/{factura}/estado-siat', [FacturaController::class, 'verificarEstado'])->whereNumber('factura');
    Route::post('/facturas/{factura}/anular', [FacturaController::class, 'anular'])->whereNumber('factura');
    Route::post('/facturas/{factura}/revertir-anulacion', [FacturaController::class, 'revertirAnulacion'])->whereNumber('factura');

    Route::post('/eventos-significativos', [EventoSignificativoController::class, 'store']);
    Route::post('/eventos-significativos/{evento}/reconciliar', [EventoSignificativoController::class, 'reconciliar'])->whereNumber('evento');
    Route::post('/eventos-significativos/{evento}/validar', [EventoSignificativoController::class, 'validar'])->whereNumber('evento');
    Route::post('/eventos-significativos/{evento}/paquete-cafc', [EventoSignificativoController::class, 'enviarPaqueteCafc'])->whereNumber('evento');
    Route::post('/paquetes-cafc/{paqueteCafc}/validar', [EventoSignificativoController::class, 'validarPaqueteCafc'])->whereNumber('paqueteCafc');

    Route::post('/catalogos/sincronizar', [CatalogoController::class, 'sincronizar'])
        ->middleware('throttle:2,10');
});