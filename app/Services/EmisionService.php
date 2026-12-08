<?php

namespace App\Services;

use App\Models\Actividad;
use App\Models\Emisor;
use App\Models\EventosSignificativo;
use App\Models\Factura;
use App\Models\MetodoPago;
use App\Models\Moneda;
use App\Models\ProductoServicio;
use App\Models\PuntoVenta;
use App\Models\RangoCafc;
use App\Models\Secuencia;
use App\Models\SiatCodigo;
use App\Models\TipoDocumentoIdentidad;
use App\Models\TipoDocumentoSector;
use App\Models\UnidadMedida;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Orquesta la emisión de una factura con el patrón de DOS FASES:
 *   FASE 1 — persistir la factura (siempre queda guardada).
 *   FASE 2 — intentar enviarla al SIAT.
 */
class EmisionService
{
    /**
     * Emite una factura para un emisor y un punto de venta (sucursal +
     * punto de venta) específico a partir de datos ya validados.
     *
     * @param Emisor     $emisor
     * @param PuntoVenta $puntoVenta  Dosificación a la que pertenece la factura.
     * @param array      $datos       ['cliente' => [...], 'detalle' => [...], 'metodo_pago' => int,
     *                                 'descuento_adicional' => float, 'referencia_externa' => ?string,
     *                                 'sistema_origen' => string, 'codigo_documento_sector' => ?int,
     *                                 'tipo_factura_documento' => ?int]
     */
    public function emitir(Emisor $emisor, PuntoVenta $puntoVenta, array $datos): Factura
    {
        $refExt = $datos['referencia_externa'] ?? null;
        if ($refExt) {
            $existente = Factura::where('emiid', $emisor->emiid)
                ->where('facsisorig', $datos['sistema_origen'])
                ->where('facrefext', $refExt)
                ->first();

            if ($existente) {
                Log::info("Factura duplicada evitada: emiid={$emisor->emiid} sistema={$datos['sistema_origen']} ref={$refExt} -> factura #{$existente->facnro}.");
                return $existente;
            }
        }

        $codigoDocumentoSector = (int) ($datos['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA);
        $tipoFacturaDocumento  = (int) ($datos['tipo_factura_documento'] ?? Factura::TIPO_CON_CREDITO_FISCAL);

        $this->validarCatalogos($emisor, $datos);
        $moneda = $this->resolverMoneda($datos);
        $montoGiftCard = round((float) ($datos['monto_gift_card'] ?? 0), 2);
        $this->validarGiftCard($datos['metodo_pago'], $montoGiftCard);
        $descuentoAdicional = round((float) ($datos['descuento_adicional'] ?? 0), 2);

        // Validar totales antes de abrir transacción y consumir secuencia.
        $totales = $this->calcularTotales($datos['detalle'], $descuentoAdicional, $montoGiftCard);

        // -------- FASE 1: persistir --------
        try {
            $factura = DB::transaction(function () use (
                $emisor,
                $puntoVenta,
                $datos,
                $moneda,
                $montoGiftCard,
                $descuentoAdicional,
                $totales,
                $codigoDocumentoSector,
                $tipoFacturaDocumento
            ) {
                $numero = $this->siguienteNumero($emisor, $puntoVenta, $codigoDocumentoSector);
                $ahora  = now();

                $factura = Factura::create([
                    'emiid'            => $emisor->emiid,
                    'facsuc'           => $puntoVenta->pvsuc,
                    'facpdv'           => $puntoVenta->pvpdv,
                    'facnro'           => $numero,
                    'facdocsec'        => $codigoDocumentoSector,
                    'facemision'       => Factura::EMISION_ONLINE,
                    'factipfac'        => $tipoFacturaDocumento,
                    'faccanthuesp'     => $datos['cantidad_huespedes'] ?? null,
                    'faccanthab'       => $datos['cantidad_habitaciones'] ?? null,
                    'faccantmay'       => $datos['cantidad_mayores'] ?? null,
                    'faccantmen'       => $datos['cantidad_menores'] ?? null,
                    'facfchingreso'    => $datos['fecha_ingreso_hospedaje'] ?? null,
                    'facfch'           => $ahora->format('Y-m-d'),
                    'fachora'          => $ahora,
                    'facnomrazon'      => mb_strtoupper($datos['cliente']['nombre_razon_social'], 'UTF-8'),
                    'facnumdoc'        => $datos['cliente']['numero_documento'],
                    'factipodoc'       => $datos['cliente']['tipo_documento'],
                    'faccompl'         => $datos['cliente']['complemento'] ?? null,
                    'facemail'         => $datos['email'] ?? null,
                    'facmetpag'        => $datos['metodo_pago'],
                    'facnrotarj'       => $datos['numero_tarjeta'] ?? null,
                    'facmonto'         => $totales['total'],
                    'facmontoiva'      => $totales['sujeto_iva'],
                    'facdesc'          => $descuentoAdicional,
                    'faccodexc'        => (int) ($datos['codigo_excepcion'] ?? 0),
                    'faccodmon'        => $moneda['codigo'],
                    'factipocambio'    => $moneda['tipo_cambio'],
                    'facmontogiftcard' => $montoGiftCard > 0 ? $montoGiftCard : null,
                    'facest'           => Factura::ESTADO_VIGENTE,
                    'facsiatest'       => Factura::SIAT_PENDIENTE,
                    'facsisorig'       => $datos['sistema_origen'],
                    'facrefext'        => $datos['referencia_externa'] ?? null,
                    'facdatosextra'    => !empty($datos['datos_extra']) ? $datos['datos_extra'] : null,
                ]);

                foreach ($datos['detalle'] as $linea) {
                    $descuentoLinea = isset($linea['descuento']) ? round((float) $linea['descuento'], 2) : null;
                    $subtotal = round(((float) $linea['cantidad'] * (float) $linea['precio_unitario']) - ($descuentoLinea ?? 0), 2);

                    $factura->detalles()->create([
                        'facdetacteco'   => $linea['actividad_economica'],
                        'facdetprodsin'  => $linea['codigo_producto_sin'],
                        'facdetcodprod'  => $linea['codigo_producto'],
                        'facdetdesc'     => $linea['descripcion'],
                        'facdetcnt'      => $linea['cantidad'],
                        'facdetunimed'   => $linea['unidad_medida'],
                        'facdetprc'      => $linea['precio_unitario'],
                        'facdetdscto'    => $descuentoLinea,
                        'facdetsub'      => $subtotal,
                        'facdettipohab'  => $linea['codigo_tipo_habitacion'] ?? null,
                        'facdetdethuesp' => $this->normalizarDetalleHuespedes($linea['detalle_huespedes'] ?? null),
                        'facdetextra'    => !empty($linea['datos_extra']) ? $linea['datos_extra'] : null,
                    ]);
                }

                return $factura;
            });
        } catch (QueryException $e) {
            if ($refExt && $this->esErrorDuplicado($e)) {
                $existente = Factura::where('emiid', $emisor->emiid)
                    ->where('facsisorig', $datos['sistema_origen'])
                    ->where('facrefext', $refExt)
                    ->first();

                if ($existente) {
                    Log::warning("Condición de carrera evitada en emisión duplicada: emiid={$emisor->emiid} ref={$refExt} -> factura #{$existente->facnro}.");
                    return $existente;
                }
            }
            throw $e;
        }

        // -------- FASE 2: enviar al SIAT (fuera de la transacción) --------
        $this->enviarAlSiat($emisor, $puntoVenta, $factura);

        return $factura->refresh();
    }

    /**
     * FASE 2: construye XML + CUF y lo envía. Actualiza el estado según la respuesta.
     */
    private function enviarAlSiat(Emisor $emisor, PuntoVenta $puntoVenta, Factura $factura): void
    {
        try {
            $this->procesarEnvio($emisor, $puntoVenta, $factura);
        } catch (Throwable $e) {
            $factura->update(['facsiatest' => Factura::SIAT_ERROR]);
            Log::error("Factura #{$factura->facnro}: error inesperado en FASE 2, marcada como error. " . $e->getMessage());
        }
    }

    private function procesarEnvio(Emisor $emisor, PuntoVenta $puntoVenta, Factura $factura): void
    {
        $siat = new SiatService($emisor, $puntoVenta->pvsuc, $puntoVenta->pvpdv);
        $contingencia = new ContingenciaService();

        $eventoActivo = EventosSignificativo::activoDe($emisor->emiid, $puntoVenta->pvsuc, $puntoVenta->pvpdv)->first();
        if ($eventoActivo) {
            $comunicacion = $siat->verifyCommunication();
            if (!($comunicacion['success'] ?? false)) {
                if ($this->bloquearSiExcedioLimiteOffline($factura, $eventoActivo)) {
                    return;
                }

                $this->emitirOffline($factura, $emisor, $eventoActivo->evecufd, $eventoActivo->evecufdctrl, $contingencia);
                Log::warning("Factura #{$factura->facnro} en offline (contingencia activa, evento {$eventoActivo->eveid}).");
                return;
            }
        }

        // Resolver CUFD vigente del emisor (intenta red).
        $cufd = $siat->getActiveCufd();

        if (!$cufd instanceof SiatCodigo) {
            if ($eventoActivo && $this->bloquearSiExcedioLimiteOffline($factura, $eventoActivo)) {
                return;
            }

            $ultimoConocido = SiatCodigo::where('emiid', $emisor->emiid)
                ->where('scotipo', SiatCodigo::TIPO_CUFD)
                ->where('scosuc', $puntoVenta->pvsuc)
                ->where('scopdv', $puntoVenta->pvpdv)
                ->latest('scoemi')
                ->first();

            if (!$ultimoConocido) {
                $factura->update(['facsiatest' => Factura::SIAT_ERROR]);
                Log::error("Factura #{$factura->facnro}: no se pudo obtener CUFD y nunca hubo uno previo para el emisor {$emisor->eminit}.");
                return;
            }

            $this->emitirOffline($factura, $emisor, $ultimoConocido->scovalor, $ultimoConocido->scocodctrl, $contingencia);
            Log::warning("Factura #{$factura->facnro} en offline (SIAT inalcanzable al pedir CUFD).");
            return;
        }

        // Construir CUF + XML en modo online.
        $factura->load('detalles');
        $builder = new SiatXmlBuilder(
            $factura,
            $emisor,
            $cufd->scovalor,
            $cufd->scocodctrl,
            SiatXmlBuilder::EMISION_ONLINE
        );
        $xml  = $builder->buildXml();
        $gzip = $builder->getGzipArchive();
        $cuf  = $builder->generateCuf();
        $hash = hash('sha256', $xml);

        $factura->update([
            'faccuf'     => $cuf,
            'faccufd'    => $cufd->scovalor,
            'facxmlhash' => $hash,
            'facleyenda' => $builder->getLeyendaUsada(),
        ]);

        // Obtener CUIS y enviar.
        $cuis = $siat->getActiveCuis();
        if (!$cuis) {
            $factura->update(['facsiatest' => Factura::SIAT_ERROR]);
            Log::error("Factura #{$factura->facnro}: sin CUIS para emitir.");
            return;
        }

        $resp = $siat->receiveInvoice(
            $cuis,
            $cufd->scovalor,
            $gzip,
            now()->format('Y-m-d\TH:i:s.v'),
            $hash,
            $factura->facid,
            (int) ($factura->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
            (int) ($factura->facemision ?? Factura::EMISION_ONLINE),
            (int) ($factura->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)
        );

        switch ($resp['status']) {
            case 'accepted':
                $path = $this->guardarXml($gzip, $factura);
                $factura->update([
                    'facsiatest' => Factura::SIAT_ACEPTADA,
                    'faccodrec'  => $resp['codigoRecepcion'] ?? null,
                    'facxmlpath' => $path,
                ]);
                (new NotificacionFacturaService())->notificarSiCorresponde($factura);

                $eventoPendiente = EventosSignificativo::pendienteDeEnvio($emisor->emiid, $puntoVenta->pvsuc, $puntoVenta->pvpdv)->first();
                if ($eventoPendiente) {
                    try {
                        if (!$contingencia->reconciliar($eventoPendiente, $emisor)) {
                            Log::warning("Reconciliación automática del evento {$eventoPendiente->eveid} no se completó — ver log anterior para el motivo.");
                        }
                    } catch (Throwable $e) {
                        Log::error("Reconciliación del evento {$eventoPendiente->eveid} falló: " . $e->getMessage());
                    }
                }
                break;

            case 'offline':
                if ($eventoActivo && $this->bloquearSiExcedioLimiteOffline($factura, $eventoActivo)) {
                    return;
                }

                $builderOffline = new SiatXmlBuilder(
                    $factura,
                    $emisor,
                    $cufd->scovalor,
                    $cufd->scocodctrl,
                    SiatXmlBuilder::EMISION_OFFLINE
                );
                $xmlOffline  = $builderOffline->buildXml();
                $gzipOffline = $builderOffline->getGzipArchive();
                $cufOffline  = $builderOffline->generateCuf();
                $hashOffline = hash('sha256', $xmlOffline);

                $path = $this->guardarXml($gzipOffline, $factura);
                $factura->update([
                    'faccuf'     => $cufOffline,
                    'facxmlhash' => $hashOffline,
                    'facemision' => Factura::EMISION_OFFLINE,
                    'facsiatest' => Factura::SIAT_OFFLINE,
                    'facxmlpath' => $path,
                ]);
                $contingencia->acoplar($factura, $emisor, $cufd->scovalor, $cufd->scocodctrl);
                Log::warning("Factura #{$factura->facnro} en offline (SIAT inaccesible).");
                break;

            default: // rejected
                $factura->update(['facsiatest' => Factura::SIAT_RECHAZADA]);
                Log::warning("Factura #{$factura->facnro} rechazada: " . ($resp['mensaje'] ?? ''));
        }
    }

    /**
     * Registra una factura CAFC: transcripción de un talón físico preimpreso.
     */
    public function emitirCafc(Emisor $emisor, PuntoVenta $puntoVenta, array $datos): Factura
    {
        $refExt = $datos['referencia_externa'] ?? null;
        if ($refExt) {
            $existente = Factura::where('emiid', $emisor->emiid)
                ->where('facsisorig', $datos['sistema_origen'])
                ->where('facrefext', $refExt)
                ->first();

            if ($existente) {
                Log::info("Factura CAFC duplicada evitada: emiid={$emisor->emiid} sistema={$datos['sistema_origen']} ref={$refExt} -> factura #{$existente->facnro}.");
                return $existente;
            }
        }

        $evento = EventosSignificativo::where('emiid', $emisor->emiid)
            ->where('evesuc', $puntoVenta->pvsuc)
            ->where('evepdv', $puntoVenta->pvpdv)
            ->whereIn('eveest', [EventosSignificativo::ESTADO_ACTIVO, EventosSignificativo::ESTADO_CERRADO])
            ->latest('eveini')
            ->first();

        if (!$evento) {
            throw new Exception("No hay ningún evento de contingencia registrado para sucursal {$puntoVenta->pvsuc}, "
                . "PDV {$puntoVenta->pvpdv}; no se puede transcribir una factura CAFC sin una contingencia asociada.");
        }

        $codigoDocumentoSector = (int) ($datos['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA);
        $tipoFacturaDocumento  = (int) ($datos['tipo_factura_documento'] ?? Factura::TIPO_CON_CREDITO_FISCAL);

        $rango = $this->validarRangoCafc($emisor, $puntoVenta, $datos['codigo_cafc'], $datos['numero_factura']);
        $this->validarCatalogos($emisor, $datos);
        $moneda = $this->resolverMoneda($datos);
        $montoGiftCard = round((float) ($datos['monto_gift_card'] ?? 0), 2);
        $this->validarGiftCard($datos['metodo_pago'], $montoGiftCard);
        $descuentoAdicional = round((float) ($datos['descuento_adicional'] ?? 0), 2);
        $totales = $this->calcularTotales($datos['detalle'], $descuentoAdicional, $montoGiftCard);

        try {
            $factura = DB::transaction(function () use (
                $emisor,
                $puntoVenta,
                $evento,
                $rango,
                $datos,
                $moneda,
                $montoGiftCard,
                $descuentoAdicional,
                $totales,
                $codigoDocumentoSector,
                $tipoFacturaDocumento
            ) {
                $factura = Factura::create([
                    'emiid'            => $emisor->emiid,
                    'facsuc'           => $puntoVenta->pvsuc,
                    'facpdv'           => $puntoVenta->pvpdv,
                    'facnro'           => $datos['numero_factura'],
                    'facdocsec'        => $codigoDocumentoSector,
                    'facemision'       => Factura::EMISION_OFFLINE,
                    'factipfac'        => $tipoFacturaDocumento,
                    'faccanthuesp'     => $datos['cantidad_huespedes'] ?? null,
                    'faccanthab'       => $datos['cantidad_habitaciones'] ?? null,
                    'faccantmay'       => $datos['cantidad_mayores'] ?? null,
                    'faccantmen'       => $datos['cantidad_menores'] ?? null,
                    'facfchingreso'    => $datos['fecha_ingreso_hospedaje'] ?? null,
                    'facfch'           => $datos['fecha_emision']->format('Y-m-d'),
                    'fachora'          => $datos['fecha_emision'],
                    'facnomrazon'      => mb_strtoupper($datos['cliente']['nombre_razon_social'], 'UTF-8'),
                    'facnumdoc'        => $datos['cliente']['numero_documento'],
                    'factipodoc'       => $datos['cliente']['tipo_documento'],
                    'faccompl'         => $datos['cliente']['complemento'] ?? null,
                    'facemail'         => $datos['email'] ?? null,
                    'facmetpag'        => $datos['metodo_pago'],
                    'facnrotarj'       => $datos['numero_tarjeta'] ?? null,
                    'facmonto'         => $totales['total'],
                    'facmontoiva'      => $totales['sujeto_iva'],
                    'facdesc'          => $descuentoAdicional,
                    'faccodexc'        => (int) ($datos['codigo_excepcion'] ?? 0),
                    'faccodmon'        => $moneda['codigo'],
                    'factipocambio'    => $moneda['tipo_cambio'],
                    'facmontogiftcard' => $montoGiftCard > 0 ? $montoGiftCard : null,
                    'facest'           => Factura::ESTADO_VIGENTE,
                    'facsiatest'       => Factura::SIAT_PENDIENTE,
                    'facsisorig'       => $datos['sistema_origen'],
                    'facrefext'        => $datos['referencia_externa'] ?? null,
                    'faceveid'         => $evento->eveid,
                    'faccafc'          => $datos['codigo_cafc'],
                    'facdatosextra'    => !empty($datos['datos_extra']) ? $datos['datos_extra'] : null,
                ]);

                foreach ($datos['detalle'] as $linea) {
                    $descuentoLinea = isset($linea['descuento']) ? round((float) $linea['descuento'], 2) : null;
                    $subtotal = round(((float) $linea['cantidad'] * (float) $linea['precio_unitario']) - ($descuentoLinea ?? 0), 2);

                    $factura->detalles()->create([
                        'facdetacteco'   => $linea['actividad_economica'],
                        'facdetprodsin'  => $linea['codigo_producto_sin'],
                        'facdetcodprod'  => $linea['codigo_producto'],
                        'facdetdesc'     => $linea['descripcion'],
                        'facdetcnt'      => $linea['cantidad'],
                        'facdetunimed'   => $linea['unidad_medida'],
                        'facdetprc'      => $linea['precio_unitario'],
                        'facdetdscto'    => $descuentoLinea,
                        'facdetsub'      => $subtotal,
                        'facdettipohab'  => $linea['codigo_tipo_habitacion'] ?? null,
                        'facdetdethuesp' => $this->normalizarDetalleHuespedes($linea['detalle_huespedes'] ?? null),
                        'facdetextra'    => !empty($linea['datos_extra']) ? $linea['datos_extra'] : null,
                    ]);
                }

                $rangoBloqueado = RangoCafc::whereKey($rango->getKey())->lockForUpdate()->first();
                if ($rangoBloqueado && ($rangoBloqueado->rcfultimo ?? 0) < $datos['numero_factura']) {
                    $rangoBloqueado->update(['rcfultimo' => $datos['numero_factura']]);
                }

                return $factura;
            });
        } catch (QueryException $e) {
            if ($refExt && $this->esErrorDuplicado($e)) {
                $existente = Factura::where('emiid', $emisor->emiid)
                    ->where('facsisorig', $datos['sistema_origen'])
                    ->where('facrefext', $refExt)
                    ->first();

                if ($existente) {
                    Log::warning("Condición de carrera evitada en transcripción CAFC duplicada: emiid={$emisor->emiid} ref={$refExt} -> factura #{$existente->facnro}.");
                    return $existente;
                }
            }
            throw $e;
        }

        $this->construirXmlCafc($emisor, $puntoVenta, $factura);

        return $factura->refresh();
    }

    /**
     * Construye el XML/CUF de una factura CAFC con el CUFD vigente ACTUAL.
     */
    private function construirXmlCafc(Emisor $emisor, PuntoVenta $puntoVenta, Factura $factura): void
    {
        try {
            $siat = new SiatService($emisor, $puntoVenta->pvsuc, $puntoVenta->pvpdv);
            $cufd = $siat->getActiveCufd();

            if (!$cufd instanceof SiatCodigo) {
                $factura->update(['facsiatest' => Factura::SIAT_ERROR]);
                Log::error("Factura CAFC #{$factura->facnro}: sin CUFD vigente para transcribir (se requiere estar en línea).");
                return;
            }

            $factura->load('detalles');
            $builder = new SiatXmlBuilder(
                $factura,
                $emisor,
                $cufd->scovalor,
                $cufd->scocodctrl,
                SiatXmlBuilder::EMISION_OFFLINE,
                $factura->faccafc
            );
            $xml  = $builder->buildXml();
            $gzip = $builder->getGzipArchive();
            $cuf  = $builder->generateCuf();
            $hash = hash('sha256', $xml);

            $factura->update([
                'faccuf'     => $cuf,
                'faccufd'    => $cufd->scovalor,
                'facxmlhash' => $hash,
                'facleyenda' => $builder->getLeyendaUsada(),
            ]);

            $path = $this->guardarXml($gzip, $factura);
            $factura->update([
                'facemision' => Factura::EMISION_OFFLINE,
                'facsiatest' => Factura::SIAT_OFFLINE,
                'facxmlpath' => $path,
            ]);
        } catch (Throwable $e) {
            $factura->update(['facsiatest' => Factura::SIAT_ERROR]);
            Log::error("Factura CAFC #{$factura->facnro}: error al construir el XML. " . $e->getMessage());
        }
    }

    /**
     * Construye el XML/CUF con un CUFD dado (vigente o de contingencia) y
     * guarda la factura como offline, acoplándola al evento significativo.
     */
    private function emitirOffline(
        Factura $factura,
        Emisor $emisor,
        string $cufdValor,
        string $controlCode,
        ContingenciaService $contingencia
    ): void {
        $factura->load('detalles');
        $builder = new SiatXmlBuilder(
            $factura,
            $emisor,
            $cufdValor,
            $controlCode,
            SiatXmlBuilder::EMISION_OFFLINE
        );
        $xml  = $builder->buildXml();
        $gzip = $builder->getGzipArchive();
        $cuf  = $builder->generateCuf();
        $hash = hash('sha256', $xml);

        $factura->update([
            'faccuf'     => $cuf,
            'faccufd'    => $cufdValor,
            'facxmlhash' => $hash,
            'facleyenda' => $builder->getLeyendaUsada(),
        ]);

        $path = $this->guardarXml($gzip, $factura);
        $factura->update([
            'facemision' => Factura::EMISION_OFFLINE,
            'facsiatest' => Factura::SIAT_OFFLINE,
            'facxmlpath' => $path,
        ]);

        $contingencia->acoplar($factura, $emisor, $cufdValor, $controlCode);
    }

    private function bloquearSiExcedioLimiteOffline(Factura $factura, EventosSignificativo $eventoActivo): bool
    {
        if (!$eventoActivo->excedioLimiteOffline()) {
            return false;
        }

        $factura->update(['facsiatest' => Factura::SIAT_ERROR]);
        Log::critical("Factura #{$factura->facnro}: evento {$eventoActivo->eveid} superó las "
            . EventosSignificativo::LIMITE_HORAS_OFFLINE . 'h de contingencia offline (inicio '
            . "{$eventoActivo->eveini}) — requiere facturación manual (CAFC), no se puede seguir "
            . 'emitiendo con este CUFD.');

        return true;
    }

    /**
     * Valida que el número de factura transcrito caiga dentro de un rango
     * CAFC autorizado y vigente para este emisor+punto de venta.
     */
    private function validarRangoCafc(Emisor $emisor, PuntoVenta $puntoVenta, string $codigoCafc, int $numeroFactura): RangoCafc
    {
        $rango = RangoCafc::where('emiid', $emisor->emiid)
            ->where('rcfsuc', $puntoVenta->pvsuc)
            ->where('rcfpdv', $puntoVenta->pvpdv)
            ->where('rcfcafc', $codigoCafc)
            ->where('rcfdesde', '<=', $numeroFactura)
            ->where('rcfhasta', '>=', $numeroFactura)
            ->where('rcflimite', '>=', now())
            ->where('rcfest', true)
            ->first();

        if (!$rango) {
            throw new Exception("El número de factura {$numeroFactura} o el código CAFC '{$codigoCafc}' no corresponden "
                . "a un rango físico autorizado y vigente para este punto de venta (sucursal {$puntoVenta->pvsuc}, "
                . "PDV {$puntoVenta->pvpdv}) del emisor {$emisor->eminit}.");
        }

        return $rango;
    }

    /**
     * Valida que los códigos del detalle, sector y cliente existan en los
     * catálogos reales sincronizados del SIAT.
     */
    private function validarCatalogos(Emisor $emisor, array $datos): void
    {
        $sector = (int) ($datos['codigo_documento_sector'] ?? Factura::SECTOR_COMPRA_VENTA);
        if (TipoDocumentoSector::exists() && !TipoDocumentoSector::where('tdscod', $sector)->exists()) {
            throw new Exception("Código de documento sector '{$sector}' no es un código válido del SIN.");
        }

        if (!TipoDocumentoIdentidad::where('tdicod', $datos['cliente']['tipo_documento'])->exists()) {
            throw new Exception("Tipo de documento de identidad '{$datos['cliente']['tipo_documento']}' no es un código válido del SIN.");
        }

        if (!MetodoPago::where('mpacod', $datos['metodo_pago'])->exists()) {
            throw new Exception("Método de pago '{$datos['metodo_pago']}' no es un código válido del SIN.");
        }

        $actividadesValidadas = [];
        $productosValidados   = [];
        $unidadesValidadas    = [];

        foreach ($datos['detalle'] as $linea) {
            $act = (string) $linea['actividad_economica'];
            if (!isset($actividadesValidadas[$act])) {
                if (!Actividad::where('emiid', $emisor->emiid)->where('actcod', $act)->where('actest', true)->exists()) {
                    throw new Exception("Actividad económica '{$act}' no está habilitada para el emisor {$emisor->eminit}.");
                }
                $actividadesValidadas[$act] = true;
            }

            $prodKey = $act . '|' . $linea['codigo_producto_sin'];
            if (!isset($productosValidados[$prodKey])) {
                if (!ProductoServicio::where('emiid', $emisor->emiid)
                    ->where('proactcod', $act)
                    ->where('procodsin', $linea['codigo_producto_sin'])
                    ->exists()) {
                    throw new Exception("Código de producto SIN '{$linea['codigo_producto_sin']}' no está habilitado para "
                        . "la actividad '{$act}' del emisor {$emisor->eminit}.");
                }
                $productosValidados[$prodKey] = true;
            }

            $uni = (string) $linea['unidad_medida'];
            if (!isset($unidadesValidadas[$uni])) {
                if (!UnidadMedida::where('unicod', $linea['unidad_medida'])->exists()) {
                    throw new Exception("Unidad de medida '{$linea['unidad_medida']}' no es un código válido del SIN.");
                }
                $unidadesValidadas[$uni] = true;
            }
        }
    }

    private function siguienteNumero(
        Emisor $emisor,
        PuntoVenta $puntoVenta,
        int $codigoDocumentoSector = Factura::SECTOR_COMPRA_VENTA
    ): int {
        $filtro = [
            'emiid'      => $emisor->emiid,
            'secsuc'     => $puntoVenta->pvsuc,
            'secpdv'     => $puntoVenta->pvpdv,
            'sectipodoc' => $codigoDocumentoSector,
        ];

        $secuencia = Secuencia::where($filtro)->lockForUpdate()->first();

        if (!$secuencia) {
            Secuencia::query()->insertOrIgnore(array_merge($filtro, [
                'secultimo' => 0,
            ]));
            $secuencia = Secuencia::where($filtro)->lockForUpdate()->first();
        }

        $nuevoNumero = $secuencia->secultimo + 1;
        $secuencia->update(['secultimo' => $nuevoNumero]);

        return $nuevoNumero;
    }

    private function calcularTotales(array $detalle, float $descuentoAdicional, float $montoGiftCard = 0): array
    {
        $total = 0.0;

        foreach ($detalle as $idx => $linea) {
            $descuentoLinea = round((float) ($linea['descuento'] ?? 0), 2);
            $subtotal = round(((float) $linea['cantidad'] * (float) $linea['precio_unitario']) - $descuentoLinea, 2);

            if ($subtotal < 0) {
                throw new Exception("El subtotal de la línea " . ($idx + 1) . " no puede ser negativo ({$subtotal}).");
            }

            $total = round($total + $subtotal, 2);
        }

        $total = round($total - $descuentoAdicional, 2);

        if ($total <= 0) {
            throw new Exception("El monto total de la factura debe ser mayor a 0 (calculado: {$total}).");
        }

        if ($montoGiftCard > $total) {
            throw new Exception("El monto de gift card ({$montoGiftCard}) no puede superar el monto total de la factura ({$total}).");
        }

        return [
            'total'      => $total,
            'sujeto_iva' => round($total - $montoGiftCard, 2),
        ];
    }

    /**
     * Resuelve codigoMoneda/tipoCambio de los datos de entrada.
     */
    private function resolverMoneda(array $datos): array
    {
        $codigoMoneda = (int) ($datos['moneda']['codigo'] ?? Moneda::BOLIVIANO);

        if (!Moneda::where('moncod', $codigoMoneda)->exists()) {
            throw new Exception("Código de moneda '{$codigoMoneda}' no es un código válido del SIN.");
        }

        if ($codigoMoneda === Moneda::BOLIVIANO) {
            $tipoCambio = 1.0;
        } else {
            $tipoCambio = (float) ($datos['moneda']['tipo_cambio'] ?? 0);
            if ($tipoCambio <= 0) {
                throw new Exception("El tipo de cambio es obligatorio y debe ser mayor a 0 cuando la moneda no es BOLIVIANO (código {$codigoMoneda}).");
            }
        }

        return ['codigo' => $codigoMoneda, 'tipo_cambio' => $tipoCambio];
    }

    /**
     * Valida que el pago con gift card corresponda al método de pago declarado.
     */
    private function validarGiftCard(int $metodoPago, float $montoGiftCard): void
    {
        if ($montoGiftCard <= 0) {
            return;
        }

        $valido = MetodoPago::where('mpacod', $metodoPago)
            ->whereRaw('UPPER(mpadesc) LIKE ?', ['%GIFT%'])
            ->exists();

        if (!$valido) {
            throw new Exception("El monto de gift card solo es válido con un método de pago que incluya GIFT-CARD; "
                . "el método de pago '{$metodoPago}' no corresponde.");
        }
    }

    private function esErrorDuplicado(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());

        return in_array($sqlState, ['23505', '23000'], true)
            || str_contains($e->getMessage(), 'facturas_dedup_unico');
    }

    private function normalizarDetalleHuespedes(mixed $valor): ?array
    {
        if ($valor === null || $valor === '' || $valor === []) {
            return null;
        }

        if (is_string($valor)) {
            $decoded = json_decode($valor, true);
            return is_array($decoded) && !empty($decoded) ? $decoded : null;
        }

        return is_array($valor) ? $valor : null;
    }

    private function guardarXml(string $gzip, Factura $factura): string
    {
        $fileName = "factura_e{$factura->emiid}_s{$factura->facdocsec}_{$factura->facsuc}_{$factura->facpdv}_{$factura->facnro}_{$factura->facid}.xml.gz";
        $path = "siat/facturas/{$fileName}";
        Storage::disk('local')->put($path, $gzip);
        return $path;
    }
}