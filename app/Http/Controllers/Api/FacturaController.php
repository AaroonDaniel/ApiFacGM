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
        // 1. Validar la estructura del JSON entrante.
        $datos = $request->validate([
            'emisor_nit'                      => 'required|string',
            'punto_venta.sucursal'            => 'nullable|integer|min:0',
            'punto_venta.punto_venta'         => 'nullable|integer|min:0',
            'referencia_externa'              => 'nullable|string|max:100',
            'metodo_pago'                     => 'required|integer',
            'codigo_documento_sector'         => 'nullable|integer|min:1',
            'tipo_factura_documento'          => 'nullable|integer|in:1,2,3',
            'descuento_adicional'             => 'nullable|numeric|min:0',
            'moneda.codigo'                   => 'nullable|integer',
            'moneda.tipo_cambio'              => 'nullable|numeric|gt:0',
            'monto_gift_card'                 => 'nullable|numeric|min:0',
            'cliente'                         => 'required|array',
            'cliente.nombre_razon_social'     => 'required|string|max:255',
            'cliente.tipo_documento'          => 'required|integer',
            'cliente.numero_documento'        => 'required|string|max:30',
            'cliente.complemento'             => 'nullable|string|max:5',
            'cliente.email'                   => 'nullable|email|max:255',
            'detalle'                         => 'required|array|min:1',
            'detalle.*.actividad_economica'   => 'required|string',
            'detalle.*.codigo_producto_sin'   => 'required|string',
            'detalle.*.codigo_producto'       => 'required|string',
            'detalle.*.descripcion'           => 'required|string|max:255',
            'detalle.*.cantidad'              => 'required|numeric|min:0',
            'detalle.*.unidad_medida'         => 'required|integer',
            'detalle.*.precio_unitario'       => 'required|numeric|min:0',
            'detalle.*.descuento'             => 'nullable|numeric|min:0',
        ]);

        // 2. Resolver emisor + punto de venta.
        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        // 3. Delegar la emisión al servicio.
        try {
            $factura = $this->emisionService->emitir($emisor, $pv, [
                'cliente'                 => $datos['cliente'],
                'detalle'                 => $datos['detalle'],
                'metodo_pago'             => $datos['metodo_pago'],
                'codigo_documento_sector' => $datos['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA,
                'tipo_factura_documento'  => $datos['tipo_factura_documento'] ?? Factura::TIPO_CON_CREDITO_FISCAL,
                'descuento_adicional'     => $datos['descuento_adicional'] ?? 0,
                'moneda'                  => $datos['moneda'] ?? [],
                'monto_gift_card'         => $datos['monto_gift_card'] ?? 0,
                'referencia_externa'      => $datos['referencia_externa'] ?? null,
                'email'                   => $datos['cliente']['email'] ?? null,
                'sistema_origen'          => $request->attributes->get('sistemaCliente')->siscod,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'exito' => false,
                'error' => 'Error al emitir la factura: ' . $e->getMessage(),
            ], 422);
        }

        // 4. Responder según el estado final (201/200/422 — recién creada).
        $codigo = match ($factura->facsiatest) {
            Factura::SIAT_ACEPTADA  => 201,
            Factura::SIAT_OFFLINE   => 200,
            Factura::SIAT_RECHAZADA => 422,
            default                 => 200,
        };

        return response()->json($this->payload($factura), $codigo);
    }

    /**
     * POST /api/facturas/cafc — registrar una factura CAFC: transcripción
     * de un talón físico preimpreso, usado cuando una contingencia superó
     * las 72h de extensión offline del CUFD (ver
     * EventosSignificativo::excedioLimiteOffline()). A diferencia de
     * store(), numero_factura y codigo_cafc son obligatorios y explícitos
     * — el número ya viene impreso en el papel, no sale de la secuencia
     * digital normal del punto de venta.
     */
    public function cafc(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'emisor_nit'                      => 'required|string',
            'punto_venta.sucursal'            => 'nullable|integer|min:0',
            'punto_venta.punto_venta'         => 'nullable|integer|min:0',
            'numero_factura'                  => 'required|integer|min:1',
            'codigo_cafc'                     => 'required|string|max:50',
            'fecha_emision'                   => 'required|date|before_or_equal:now',
            'referencia_externa'              => 'nullable|string|max:100',
            'metodo_pago'                     => 'required|integer',
            'codigo_documento_sector'         => 'nullable|integer|min:1',
            'tipo_factura_documento'          => 'nullable|integer|in:1,2,3',
            'descuento_adicional'             => 'nullable|numeric|min:0',
            'moneda.codigo'                   => 'nullable|integer',
            'moneda.tipo_cambio'              => 'nullable|numeric|gt:0',
            'monto_gift_card'                 => 'nullable|numeric|min:0',
            'cliente'                         => 'required|array',
            'cliente.nombre_razon_social'     => 'required|string|max:255',
            'cliente.tipo_documento'          => 'required|integer',
            'cliente.numero_documento'        => 'required|string|max:30',
            'cliente.complemento'             => 'nullable|string|max:5',
            'cliente.email'                   => 'nullable|email|max:255',
            'detalle'                         => 'required|array|min:1',
            'detalle.*.actividad_economica'   => 'required|string',
            'detalle.*.codigo_producto_sin'   => 'required|string',
            'detalle.*.codigo_producto'       => 'required|string',
            'detalle.*.descripcion'           => 'required|string|max:255',
            'detalle.*.cantidad'              => 'required|numeric|min:0',
            'detalle.*.unidad_medida'         => 'required|integer',
            'detalle.*.precio_unitario'       => 'required|numeric|min:0',
            'detalle.*.descuento'             => 'nullable|numeric|min:0',
        ]);

        $resuelto = $this->resolverEmisorYPuntoVenta($request, $datos['emisor_nit'], $datos['punto_venta'] ?? null);
        if ($resuelto instanceof JsonResponse) {
            return $resuelto;
        }
        [$emisor, $pv] = $resuelto;

        try {
            $factura = $this->emisionService->emitirCafc($emisor, $pv, [
                'cliente'                 => $datos['cliente'],
                'detalle'                 => $datos['detalle'],
                'metodo_pago'             => $datos['metodo_pago'],
                'codigo_documento_sector' => $datos['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA,
                'tipo_factura_documento'  => $datos['tipo_factura_documento'] ?? Factura::TIPO_CON_CREDITO_FISCAL,
                'descuento_adicional'     => $datos['descuento_adicional'] ?? 0,
                'moneda'                  => $datos['moneda'] ?? [],
                'monto_gift_card'         => $datos['monto_gift_card'] ?? 0,
                'referencia_externa'      => $datos['referencia_externa'] ?? null,
                'email'                   => $datos['cliente']['email'] ?? null,
                'sistema_origen'          => $request->attributes->get('sistemaCliente')->siscod,
                'numero_factura'          => $datos['numero_factura'],
                'codigo_cafc'             => $datos['codigo_cafc'],
                'fecha_emision'           => Carbon::parse($datos['fecha_emision']),
            ]);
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
     *
     * Siempre responde 200: se trata de una lectura, no de un intento de
     * emisión, así que el estado SIAT de la factura no debe alterar el
     * código HTTP.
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
     * POST /api/facturas/{factura}/revertir-anulacion — revertir una
     * anulación hecha por error.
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
     * GET /api/facturas/{factura}/estado-siat — le pregunta al SIAT en
     * tiempo real cuál es el estado oficial de la factura en sus
     * servidores (VÁLIDA, ANULADA, o NO EXISTE), en vez de confiar solo en
     * el estado que guardamos localmente al momento de la emisión.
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
            'exito' => true,
            'factura' => [
                'id'  => $factura->facid,
                'cuf' => $factura->faccuf,
            ],
            'estado_siat' => $resultado['status'],
            'descripcion' => $resultado['descripcion'] ?? null,
        ], 200);
    }

    /**
     * Arma el cuerpo JSON con el estado de la factura.
     */
    private function payload(Factura $factura): array
    {
        return [
            'exito'   => in_array($factura->facsiatest, [Factura::SIAT_ACEPTADA, Factura::SIAT_OFFLINE]),
            'factura' => [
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
            ],
            'representacion_grafica' => $this->representacionGrafica($factura),
        ];
    }

    /**
     * Datos que el sistema cliente necesita para renderizar la factura
     * (QR + leyendas) sin tener que calcular nada por su cuenta. Sin CUF
     * (rechazada, pendiente, error) todavía no hay nada que representar.
     * Lógica en Factura::qrUrl()/leyendas() — compartida con el correo
     * automático al comprador (ver App\Mail\FacturaAceptadaMail).
     */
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

    /**
     * POST /api/facturas/lote — emitir varias facturas en una sola petición.
     */
    public function lote(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'facturas'                                   => 'required|array|min:1|max:50',
            'facturas.*.emisor_nit'                      => 'required|string',
            'facturas.*.punto_venta.sucursal'            => 'nullable|integer|min:0',
            'facturas.*.punto_venta.punto_venta'         => 'nullable|integer|min:0',
            'facturas.*.referencia_externa'              => 'nullable|string|max:100',
            'facturas.*.metodo_pago'                     => 'required|integer',
            'facturas.*.codigo_documento_sector'         => 'nullable|integer|min:1',
            'facturas.*.tipo_factura_documento'          => 'nullable|integer|in:1,2,3',
            'facturas.*.descuento_adicional'             => 'nullable|numeric|min:0',
            'facturas.*.moneda.codigo'                   => 'nullable|integer',
            'facturas.*.moneda.tipo_cambio'              => 'nullable|numeric|gt:0',
            'facturas.*.monto_gift_card'                 => 'nullable|numeric|min:0',
            'facturas.*.cliente'                         => 'required|array',
            'facturas.*.cliente.nombre_razon_social'     => 'required|string|max:255',
            'facturas.*.cliente.tipo_documento'          => 'required|integer',
            'facturas.*.cliente.numero_documento'        => 'required|string|max:30',
            'facturas.*.cliente.complemento'             => 'nullable|string|max:5',
            'facturas.*.cliente.email'                   => 'nullable|email|max:255',
            'facturas.*.detalle'                         => 'required|array|min:1',
            'facturas.*.detalle.*.actividad_economica'   => 'required|string',
            'facturas.*.detalle.*.codigo_producto_sin'   => 'required|string',
            'facturas.*.detalle.*.codigo_producto'       => 'required|string',
            'facturas.*.detalle.*.descripcion'           => 'required|string|max:255',
            'facturas.*.detalle.*.cantidad'              => 'required|numeric|min:0',
            'facturas.*.detalle.*.unidad_medida'         => 'required|integer',
            'facturas.*.detalle.*.precio_unitario'       => 'required|numeric|min:0',
            'facturas.*.detalle.*.descuento'             => 'nullable|numeric|min:0',
        ]);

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
                $factura = $this->emisionService->emitir($emisor, $pv, [
                    'cliente'                 => $item['cliente'],
                    'detalle'                 => $item['detalle'],
                    'metodo_pago'             => $item['metodo_pago'],
                    'codigo_documento_sector' => $item['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA,
                    'tipo_factura_documento'  => $item['tipo_factura_documento'] ?? Factura::TIPO_CON_CREDITO_FISCAL,
                    'descuento_adicional'     => $item['descuento_adicional'] ?? 0,
                    'moneda'                  => $item['moneda'] ?? [],
                    'monto_gift_card'         => $item['monto_gift_card'] ?? 0,
                    'referencia_externa'      => $item['referencia_externa'] ?? null,
                    'email'                   => $item['cliente']['email'] ?? null,
                    'sistema_origen'          => $sistemaOrigen,
                ]);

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

        $total = count($datos['facturas']);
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
}