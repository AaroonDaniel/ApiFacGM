<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResuelveEmisorYPuntoVenta;
use App\Http\Controllers\Controller;
use App\Services\SiatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SiatOperacionesController extends Controller
{
    use ResuelveEmisorYPuntoVenta;

    public function verificarNit(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'emisor_nit'              => 'required|string',
            'nit_verificar'           => 'required|string|max:20',
            'punto_venta.sucursal'    => 'nullable|integer|min:0',
            'punto_venta.punto_venta' => 'nullable|integer|min:0',
        ]);

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        $siat = new SiatService($emisor, $pv->pvsuc, $pv->pvpdv);
        $cuis = $siat->getActiveCuis();
        if (!$cuis) {
            return response()->json(['exito' => false, 'error' => 'No hay CUIS vigente para el emisor.'], 422);
        }

        $res = $siat->verificarNit($cuis, $datos['nit_verificar']);
        if (!($res['success'] ?? false)) {
            return response()->json(['exito' => false, 'error' => $res['mensaje'] ?? 'Error al verificar NIT.'], 502);
        }

        return response()->json([
            'exito'   => true,
            'nit'     => $datos['nit_verificar'],
            'valido'  => $res['valido'],
            'codigo'  => $res['codigo'],
            'mensaje' => $res['mensaje'],
        ], 200);
    }

    public function consultarPuntosVenta(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'emisor_nit'              => 'required|string',
            'punto_venta.sucursal'    => 'nullable|integer|min:0',
            'punto_venta.punto_venta' => 'nullable|integer|min:0',
        ]);

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        $siat = new SiatService($emisor, $pv->pvsuc, $pv->pvpdv);
        $cuis = $siat->getActiveCuis();
        if (!$cuis) {
            return response()->json(['exito' => false, 'error' => 'No hay CUIS vigente para el emisor.'], 422);
        }

        $res = $siat->consultaPuntoVenta($cuis);
        if (!($res['success'] ?? false)) {
            return response()->json(['exito' => false, 'error' => $res['mensaje'] ?? 'No se pudieron consultar los puntos de venta.'], 422);
        }

        return response()->json([
            'exito'        => true,
            'sucursal'     => $pv->pvsuc,
            'puntos_venta' => $res['puntos_venta'],
        ], 200);
    }

    public function registrarPuntoVenta(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'emisor_nit'              => 'required|string',
            'codigo_tipo_punto_venta' => 'required|integer|min:1|max:6',
            'nombre'                  => 'required|string|max:100',
            'descripcion'             => 'required|string|max:200',
            'punto_venta.sucursal'    => 'nullable|integer|min:0',
            'punto_venta.punto_venta' => 'nullable|integer|min:0',
        ]);

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        $siat = new SiatService($emisor, $pv->pvsuc, $pv->pvpdv);
        $cuis = $siat->getActiveCuis();
        if (!$cuis) {
            return response()->json(['exito' => false, 'error' => 'No hay CUIS vigente para el emisor.'], 422);
        }

        $res = $siat->registroPuntoVenta(
            $cuis,
            (int) $datos['codigo_tipo_punto_venta'],
            $datos['nombre'],
            $datos['descripcion']
        );

        if (!($res['success'] ?? false)) {
            return response()->json(['exito' => false, 'error' => $res['mensaje'] ?? 'No se pudo registrar el punto de venta.'], 422);
        }

        return response()->json([
            'exito'              => true,
            'codigo_punto_venta' => $res['codigo_punto_venta'],
            'mensaje'            => $res['mensaje'],
        ], 201);
    }

    public function cerrarPuntoVenta(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'emisor_nit'              => 'required|string',
            'codigo_punto_venta'      => 'required|integer|min:1',
            'punto_venta.sucursal'    => 'nullable|integer|min:0',
            'punto_venta.punto_venta' => 'nullable|integer|min:0',
        ]);

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        $siat = new SiatService($emisor, $pv->pvsuc, $pv->pvpdv);
        $cuis = $siat->getActiveCuis();
        if (!$cuis) {
            return response()->json(['exito' => false, 'error' => 'No hay CUIS vigente para el emisor.'], 422);
        }

        $res = $siat->cierrePuntoVenta($cuis, (int) $datos['codigo_punto_venta']);
        if (!($res['success'] ?? false)) {
            return response()->json(['exito' => false, 'error' => $res['mensaje'] ?? 'No se pudo cerrar el punto de venta.'], 422);
        }

        return response()->json([
            'exito'              => true,
            'codigo_punto_venta' => $res['codigo_punto_venta'],
            'mensaje'            => $res['mensaje'],
        ], 200);
    }
}