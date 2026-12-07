<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResuelveEmisorYPuntoVenta;
use App\Http\Controllers\Controller;
use App\Models\Factura;
use App\Services\AnulacionService;
use App\Services\EmisionService;
use App\Services\SiatService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class FacturaController extends Controller
{
    use ResuelveEmisorYPuntoVenta;

    public function __construct(
        private EmisionService $emisionService,
        private AnulacionService $anulacionService,
    ) {}

    /**
     * POST /api/facturas — emitir una factura.
     */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate($this->reglasComunes());

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        try {
            $factura = $this->emisionService->emitir(
                $emisor,
                $pv,
                $this->extraerDatosEmision($datos, $request->attributes->get('sistemaCliente')->siscod)
            );
        } catch (Throwable $e) {
            return response()->json([
                'exito' => false,
                'error' => 'Error al emitir la factura: ' . $e->getMessage(),
            ], 422);
        }

        $codigo = match ($factura->facsiatest) {
            Factura::SIAT_ACEPTADA  => 201,
            Factura::SIAT_OFFLINE   => 200,
            Factura::SIAT_RECHAZADA => 422,
            default                 => 200,
        };

        return response()->json($this->payload($factura), $codigo);
    }

    /**
     * POST /api/facturas/cafc — registrar una factura CAFC.
     */
    public function cafc(Request $request): JsonResponse
    {
        $datos = $request->validate(array_merge([
            'numero_factura' => 'required|integer|min:1',
            'codigo_cafc'    => 'required|string|max:50',
            'fecha_emision'  => 'required|date|before_or_equal:now',
        ], $this->reglasComunes()));

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        try {
            $payloadEmision = array_merge(
                $this->extraerDatosEmision($datos, $request->attributes->get('sistemaCliente')->siscod),
                [
                    'numero_factura' => $datos['numero_factura'],
                    'codigo_cafc'    => $datos['codigo_cafc'],
                    'fecha_emision'  => Carbon::parse($datos['fecha_emision']),
                ]
            );

            $factura = $this->emisionService->emitirCafc($emisor, $pv, $payloadEmision);
        } catch (Throwable $e) {
            return response()->json([
                'exito' => false,
                'error' => 'Error al transcribir la factura CAFC: ' . $e->getMessage(),
            ], 422);
        }

        $codigo = match ($factura->facsiatest) {
            Factura::SIAT_OFFLINE   => 200,
            Factura::SIAT_RECHAZADA => 422,
            default                 => 200,
        };

        return response()->json($this->payload($factura), $codigo);
    }

    /**
     * GET /api/facturas/{factura} — consultar una factura.
     */
    public function show(Request $request, Factura $factura): JsonResponse
    {
        if ($factura->facsisorig !== $request->attributes->get('sistemaCliente')->siscod) {
            return response()->json([
                'exito' => false,
                'error' => 'No tienes acceso a esta factura.',
            ], 403);
        }

        return response()->json($this->payload($factura->load('detalles')), 200);
    }

    /**
     * POST /api/facturas/{factura}/anular — anular una factura ya aceptada.
     */
    public function anular(Request $request, Factura $factura): JsonResponse
    {
        if ($factura->facsisorig !== $request->attributes->get('sistemaCliente')->siscod) {
            return response()->json([
                'exito' => false,
                'error' => 'No tienes acceso a esta factura.',
            ], 403);
        }

        $datos = $request->validate([
            'codigo_motivo' => 'required|integer',
        ]);

        try {
            $factura = $this->anulacionService->anular($factura, $datos['codigo_motivo']);
        } catch (Throwable $e) {
            return response()->json([
                'exito' => false,
                'error' => $e->getMessage(),
            ], 422);
        }

        return response()->json($this->payload($factura), 200);
    }

    /**
     * POST /api/facturas/{factura}/revertir-anulacion — revertir una anulación.
     */
    public function revertirAnulacion(Request $request, Factura $factura): JsonResponse
    {
        if ($factura->facsisorig !== $request->attributes->get('sistemaCliente')->siscod) {
            return response()->json([
                'exito' => false,
                'error' => 'No tienes acceso a esta factura.',
            ], 403);
        }

        try {
            $factura = $this->anulacionService->revertirAnulacion($factura);
        } catch (Throwable $e) {
            return response()->json([
                'exito' => false,
                'error' => $e->getMessage(),
            ], 422);
        }

        return response()->json($this->payload($factura), 200);
    }

    /**
     * GET /api/facturas/{factura}/estado-siat — consultar estado oficial ante el SIAT.
     */
    public function verificarEstado(Request $request, Factura $factura): JsonResponse
    {
        if ($factura->facsisorig !== $request->attributes->get('sistemaCliente')->siscod) {
            return response()->json([
                'exito' => false,
                'error' => 'No tienes acceso a esta factura.',
            ], 403);
        }

        if (!$factura->faccuf || !$factura->faccufd) {
            return response()->json([
                'exito' => false,
                'error' => 'Esta factura todavía no tiene CUF/CUFD asignado; no se puede consultar su estado ante el SIAT.',
            ], 422);
        }

        $emisor = $factura->emisor;
        $siat   = new SiatService($emisor, $factura->facsuc, $factura->facpdv);

        $cuis = $siat->getActiveCuis();
        if (!$cuis) {
            return response()->json([
                'exito' => false,
                'error' => 'No se pudo obtener un CUIS vigente para consultar al SIAT.',
            ], 422);
        }

        $resultado = $siat->verificarEstadoFactura(
            $cuis,
            $factura->faccufd,
            $factura->faccuf,
            $factura->facid,
            (int) ($factura->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
            (int) ($factura->facemision ?? ($factura->facsiatest === Factura::SIAT_OFFLINE ? Factura::EMISION_OFFLINE : Factura::EMISION_ONLINE)),
            (int) ($factura->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL),
        );

        if (!($resultado['success'] ?? false)) {
            return response()->json([
                'exito' => false,
                'error' => $resultado['mensaje'] ?? 'No se pudo consultar el estado ante el SIAT.',
            ], 502);
        }

        return response()->json([
            'exito'   => true,
            'factura' => [
                'id'  => $factura->facid,
                'cuf' => $factura->faccuf,
            ],
            'estado_siat' => $resultado['status'],
            'descripcion' => $resultado['descripcion'] ?? null,
        ], 200);
    }

    /**
     * POST /api/facturas/lote — emitir varias facturas en una sola petición.
     */
    public function lote(Request $request): JsonResponse
    {
        $datos = $request->validate(array_merge(
            ['facturas' => 'required|array|min:1|max:50'],
            $this->reglasComunes('facturas.*.')
        ));

        $sistemaOrigen = $request->attributes->get('sistemaCliente')->siscod;
        $resultados    = [];
        $aceptadas     = 0;
        $offline       = 0;
        $rechazadas    = 0;
        $errores       = 0;

        foreach ($datos['facturas'] as $indice => $item) {
            $resuelto = $this->resolverEmisorYPuntoVenta($request, $item['emisor_nit'], $item['punto_venta'] ?? null);
            if ($resuelto instanceof JsonResponse) {
                $errores++;
                $dataError    = $resuelto->getData(true);
                $resultados[] = [
                    'indice'             => $indice,
                    'referencia_externa' => $item['referencia_externa'] ?? null,
                    'exito'              => false,
                    'error'              => $dataError['error'] ?? 'No se pudo resolver el emisor o punto de venta.',
                ];
                continue;
            }
            [$emisor, $pv] = $resuelto;

            try {
                $factura = $this->emisionService->emitir(
                    $emisor,
                    $pv,
                    $this->extraerDatosEmision($item, $sistemaOrigen)
                );

                match ($factura->facsiatest) {
                    Factura::SIAT_ACEPTADA  => $aceptadas++,
                    Factura::SIAT_OFFLINE   => $offline++,
                    Factura::SIAT_RECHAZADA => $rechazadas++,
                    default                 => $errores++,
                };

                $resultados[] = array_merge([
                    'indice'             => $indice,
                    'referencia_externa' => $item['referencia_externa'] ?? null,
                ], $this->payload($factura));
            } catch (Throwable $e) {
                $errores++;
                $resultados[] = [
                    'indice'             => $indice,
                    'referencia_externa' => $item['referencia_externa'] ?? null,
                    'exito'              => false,
                    'error'              => 'Error al emitir la factura: ' . $e->getMessage(),
                ];
            }
        }

        $total      = count($datos['facturas']);
        $codigoHttp = ($aceptadas + $offline) > 0 ? 200 : 422;

        return response()->json([
            'exito'   => ($aceptadas + $offline) > 0,
            'resumen' => [
                'total'      => $total,
                'aceptadas'  => $aceptadas,
                'offline'    => $offline,
                'rechazadas' => $rechazadas,
                'errores'    => $errores,
            ],
            'resultados' => $resultados,
        ], $codigoHttp);
    }

    /**
     * Reglas de validación compartidas por store(), cafc() y lote().
     */
    private function reglasComunes(string $prefijo = ''): array
    {
        return [
            "{$prefijo}emisor_nit"                                         => 'required|string',
            "{$prefijo}punto_venta.sucursal"                               => 'nullable|integer|min:0',
            "{$prefijo}punto_venta.punto_venta"                            => 'nullable|integer|min:0',
            "{$prefijo}referencia_externa"                                 => 'nullable|string|max:100',
            "{$prefijo}metodo_pago"                                        => 'required|integer',
            "{$prefijo}numero_tarjeta"                                     => ['nullable', 'string', 'regex:/^\d{4}0{8}\d{4}$/'],
            "{$prefijo}codigo_documento_sector"                            => 'nullable|integer|min:1',
            "{$prefijo}tipo_factura_documento"                             => 'nullable|integer|in:1,2,3',
            "{$prefijo}codigo_excepcion"                                   => 'nullable|integer|in:0,1',
            "{$prefijo}descuento_adicional"                                => 'nullable|numeric|min:0',
            "{$prefijo}moneda.codigo"                                      => 'nullable|integer',
            "{$prefijo}moneda.tipo_cambio"                                 => 'nullable|numeric|gt:0',
            "{$prefijo}monto_gift_card"                                    => 'nullable|numeric|min:0',
            // Campos específicos de cabecera para Sector 16 (Hoteles)
            "{$prefijo}cantidad_huespedes"                                 => 'nullable|integer|min:0',
            "{$prefijo}cantidad_habitaciones"                              => 'nullable|integer|min:0',
            "{$prefijo}cantidad_mayores"                                   => 'nullable|integer|min:0',
            "{$prefijo}cantidad_menores"                                   => 'nullable|integer|min:0',
            "{$prefijo}fecha_ingreso_hospedaje"                            => 'nullable|date',
            // Comprador
            "{$prefijo}cliente"                                            => 'required|array',
            "{$prefijo}cliente.nombre_razon_social"                        => 'required|string|max:255',
            "{$prefijo}cliente.tipo_documento"                             => 'required|integer',
            "{$prefijo}cliente.numero_documento"                           => 'required|string|max:30',
            "{$prefijo}cliente.complemento"                                => 'nullable|string|max:5',
            "{$prefijo}cliente.email"                                      => 'nullable|email|max:255',
            // Detalle
            "{$prefijo}detalle"                                            => 'required|array|min:1',
            "{$prefijo}detalle.*.actividad_economica"                      => 'required|string',
            "{$prefijo}detalle.*.codigo_producto_sin"                      => 'required|string',
            "{$prefijo}detalle.*.codigo_producto"                          => 'required|string',
            "{$prefijo}detalle.*.codigo_tipo_habitacion"                   => 'nullable|integer|min:1',
            "{$prefijo}detalle.*.descripcion"                              => 'required|string|max:255',
            "{$prefijo}detalle.*.cantidad"                                 => 'required|numeric|min:0',
            "{$prefijo}detalle.*.unidad_medida"                            => 'required|integer',
            "{$prefijo}detalle.*.precio_unitario"                          => 'required|numeric|min:0',
            "{$prefijo}detalle.*.descuento"                                => 'nullable|numeric|min:0',
            "{$prefijo}detalle.*.detalle_huespedes"                        => 'nullable|array',
            "{$prefijo}detalle.*.detalle_huespedes.*.nombreHuesped"        => 'required|string|max:150',
            "{$prefijo}detalle.*.detalle_huespedes.*.documentoIdentificacion" => 'required|string|max:30',
            "{$prefijo}detalle.*.detalle_huespedes.*.codigoPais"           => 'required|string|max:10',
        ];
    }

    /**
     * Normaliza el payload validado antes de enviarlo a EmisionService.
     */
    private function extraerDatosEmision(array $datos, string $sistemaOrigen): array
    {
        return [
            'cliente'                 => $datos['cliente'],
            'detalle'                 => $datos['detalle'],
            'metodo_pago'             => $datos['metodo_pago'],
            'numero_tarjeta'          => $datos['numero_tarjeta'] ?? null,
            'codigo_documento_sector' => $datos['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA,
            'tipo_factura_documento'  => $datos['tipo_factura_documento'] ?? Factura::TIPO_CON_CREDITO_FISCAL,
            'codigo_excepcion'        => $datos['codigo_excepcion'] ?? 0,
            'descuento_adicional'     => $datos['descuento_adicional'] ?? 0,
            'moneda'                  => $datos['moneda'] ?? [],
            'monto_gift_card'         => $datos['monto_gift_card'] ?? 0,
            'cantidad_huespedes'      => $datos['cantidad_huespedes'] ?? null,
            'cantidad_habitaciones'   => $datos['cantidad_habitaciones'] ?? null,
            'cantidad_mayores'        => $datos['cantidad_mayores'] ?? null,
            'cantidad_menores'        => $datos['cantidad_menores'] ?? null,
            'fecha_ingreso_hospedaje' => isset($datos['fecha_ingreso_hospedaje'])
                ? Carbon::parse($datos['fecha_ingreso_hospedaje'])
                : null,
            'referencia_externa'      => $datos['referencia_externa'] ?? null,
            'email'                   => $datos['cliente']['email'] ?? null,
            'sistema_origen'          => $sistemaOrigen,
        ];
    }

    /**
     * Arma el cuerpo JSON con el estado de la factura.
     */
    private function payload(Factura $factura): array
    {
        $datosFactura = [
            'id'                      => $factura->facid,
            'numero'                  => $factura->facnro,
            'codigo_documento_sector' => (int) ($factura->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
            'codigo_emision'          => (int) ($factura->facemision ?? Factura::EMISION_ONLINE),
            'tipo_factura_documento'  => (int) ($factura->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL),
            'cuf'                     => $factura->faccuf,
            'cufd'                    => $factura->faccufd,
            'hash_sha256'             => $factura->facxmlhash,
            'codigo_cafc'             => $factura->faccafc,
            'estado'                  => $factura->facest,
            'siat_estado'             => $factura->facsiatest,
            'codigo_recepcion'        => $factura->faccodrec,
            'fecha_emision'           => $factura->fachora?->format('Y-m-d\TH:i:s.v'),
            'motivo_anulacion'        => $factura->facmotanul,
            'fecha_anulacion'         => $factura->facfchanul?->format('Y-m-d\TH:i:s.v'),
        ];

        if ((int) $factura->facdocsec === Factura::SECTOR_HOTELES) {
            $datosFactura['hospedaje'] = [
                'cantidad_huespedes'      => $factura->faccanthuesp,
                'cantidad_habitaciones'   => $factura->faccanthab,
                'cantidad_mayores'        => $factura->faccantmay,
                'cantidad_menores'        => $factura->faccantmen,
                'fecha_ingreso_hospedaje' => $factura->facfchingreso?->format('Y-m-d\TH:i:s.v'),
            ];
        }

        return [
            'exito'                  => in_array($factura->facsiatest, [Factura::SIAT_ACEPTADA, Factura::SIAT_OFFLINE]),
            'factura'                => $datosFactura,
            'representacion_grafica' => $this->representacionGrafica($factura),
        ];
    }

    private function representacionGrafica(Factura $factura): ?array
    {
        if (!$factura->faccuf) {
            return null;
        }

        return [
            'qr_url'   => $factura->qrUrl(),
            'leyendas' => $factura->leyendas(),
        ];
    }
}