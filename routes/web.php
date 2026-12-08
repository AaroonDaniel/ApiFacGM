<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PanelConfiguracionController;
use App\Http\Controllers\RepresentacionGraficaController;

Route::prefix('panel')->name('panel.')->group(function () {
    Route::get('/', [PanelConfiguracionController::class, 'index'])->name('index');
    Route::post('/sistemas', [PanelConfiguracionController::class, 'storeSistema'])->name('sistemas.store');
    Route::post('/emisores', [PanelConfiguracionController::class, 'storeEmisor'])->name('emisores.store');
    Route::post('/puntos-venta', [PanelConfiguracionController::class, 'storePuntoVenta'])->name('puntos-venta.store');
    Route::post('/emisores/{emisor}/vincular', [PanelConfiguracionController::class, 'vincularSistema'])
        ->whereNumber('emisor')
        ->name('emisores.vincular');
    Route::post('/siat/cuis', [PanelConfiguracionController::class, 'gestionarCuis'])->name('siat.cuis');
    Route::post('/siat/cufd', [PanelConfiguracionController::class, 'generarCufd'])->name('siat.cufd');
    Route::post('/siat/catalogos', [PanelConfiguracionController::class, 'sincronizarCatalogos'])->name('siat.catalogos');
    Route::post('/sistemas/{sistema}/regenerar-key', [PanelConfiguracionController::class, 'regenerarApiKey'])
        ->whereNumber('sistema')
        ->name('sistemas.regenerar-key');
    Route::put('/sistemas/{sistema}', [PanelConfiguracionController::class, 'updateSistema'])
        ->whereNumber('sistema')
        ->name('sistemas.update');
    Route::delete('/sistemas/{sistema}', [PanelConfiguracionController::class, 'destroySistema'])
        ->whereNumber('sistema')
        ->name('sistemas.destroy');
    Route::patch('/sistemas/{sistema}/toggle-estado', [PanelConfiguracionController::class, 'toggleEstadoSistema'])
        ->whereNumber('sistema')
        ->name('sistemas.toggle-estado');
});

if (app()->isLocal()) {
    Route::get('/test-factura.html', function () {
        return response()
            ->file(resource_path('dev/test-factura.html'), ['Content-Type' => 'text/html; charset=UTF-8']);
    });
}
Route::get('/factura/ver/{cuf}', [RepresentacionGraficaController::class, 'show'])
    ->where('cuf', '[A-Za-z0-9\-]+')
    ->middleware('throttle:30,1')
    ->name('factura.ver');