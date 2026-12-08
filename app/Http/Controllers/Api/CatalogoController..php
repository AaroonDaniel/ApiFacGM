<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SincronizarCatalogosSiatJob;
use Illuminate\Http\JsonResponse;

class CatalogoController extends Controller
{
    public function sincronizar(): JsonResponse
    {
        SincronizarCatalogosSiatJob::dispatch();

        return response()->json([
            'exito'   => true,
            'mensaje' => 'Sincronizacion de catalogos SIAT encolada correctamente.',
        ], 202);
    }
}