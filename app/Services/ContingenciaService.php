<?php

namespace App\Services;

use App\Models\Emisor;
use App\Models\EventosSignificativo;
use App\Models\Factura;
use App\Models\PaqueteCafc;
use App\Models\PuntoVenta;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Orquesta el ciclo de vida de un Evento Significativo por caída del SIAT:
 *
 *  1. acoplar(): asocia cada factura offline al evento 'activo' del PDV.
 *  2. reconciliar(): al recuperar conexión, cierra y registra el evento
 *     ante el SIAT, empaqueta las facturas válidas y envía el paquete.
 *  3. validar() / validarCafc(): consulta el resultado de validación del
 *     paquete y actualiza el estado final de cada factura.
 */
class ContingenciaService
{
    public const MAX_FACTURAS_POR_PAQUETE = 500;

    /**
     * Devuelve el evento 'activo' del PDV, o crea uno nuevo de forma atómica.
     */
    public function acoplar(Factura $factura, Emisor $emisor, string $cufdUsado, string $controlCodeUsado): EventosSignificativo
    {
        return DB::transaction(function () use ($factura, $emisor, $cufdUsado, $controlCodeUsado) {
            // Bloquear emisor evita que dos facturas offline simultáneas creen dos eventos activos.
            Emisor::whereKey($emisor->emiid)->lockForUpdate()->first();

            $evento = EventosSignificativo::activoDe($emisor->emiid, $factura->facsuc, $factura->facpdv)
                ->lockForUpdate()
                ->first();

            if (!$evento) {
                $evento = EventosSignificativo::create([
                    'emiid'       => $emisor->emiid,
                    'evesuc'      => $factura->facsuc,
                    'evepdv'      => $factura->facpdv,
                    'evecod'      => EventosSignificativo::COD_SIN_INACCESIBLE,
                    'evedesc'     => 'SIAT inaccesible (detectado automáticamente)',
                    'eveini'      => $factura->fachora ?? now(),
                    'evecufd'     => $cufdUsado,
                    'evecufdctrl' => $controlCodeUsado,
                    'eveest'      => EventosSignificativo::ESTADO_ACTIVO,
                ]);
            }

            $factura->update(['faceveid' => $evento->eveid]);

            return $evento;
        });
    }

    /**
     * Registra manualmente un Evento Significativo (corte de energía, falla
     * de software/hardware, etc.) e intenta reconciliarlo de inmediato.
     *
     * @throws Exception si ya hay un evento activo para ese punto de venta.
     */
    public function registrarManual(
        Emisor $emisor,
        PuntoVenta $puntoVenta,
        int $codigoMotivo,
        string $descripcion,
        CarbonInterface $inicio,
        CarbonInterface $fin
    ): EventosSignificativo {
        $existente = EventosSignificativo::activoDe($emisor->emiid, $puntoVenta->pvsuc, $puntoVenta->pvpdv)->first();
        if ($existente) {
            throw new Exception("Ya hay un evento significativo activo (#{$existente->eveid}) para este punto de venta "
                . "(sucursal {$puntoVenta->pvsuc}, PDV {$puntoVenta->pvpdv}); no se puede registrar uno nuevo "
                . 'mientras el anterior no se resuelva.');
        }

        $siat = $this->crearSiatService($emisor, $puntoVenta->pvsuc, $puntoVenta->pvpdv);
        $cufdActual = $siat->getActiveCufd();

        if (!$cufdActual) {
            throw new Exception('No se pudo obtener un CUFD vigente para registrar el evento (se requiere estar en línea).');
        }

        $evento = DB::transaction(function () use (
            $emisor,
            $puntoVenta,
            $codigoMotivo,
            $descripcion,
            $inicio,
            $fin,
            $cufdActual
        ) {
            Emisor::whereKey($emisor->emiid)->lockForUpdate()->first();

            $existenteTx = EventosSignificativo::activoDe($emisor->emiid, $puntoVenta->pvsuc, $puntoVenta->pvpdv)
                ->lockForUpdate()
                ->first();

            if ($existenteTx) {
                throw new Exception("Ya hay un evento significativo activo (#{$existenteTx->eveid}) para este punto de venta "
                    . "(sucursal {$puntoVenta->pvsuc}, PDV {$puntoVenta->pvpdv}); no se puede registrar uno nuevo "
                    . 'mientras el anterior no se resuelva.');
            }

            return EventosSignificativo::create([
                'emiid'       => $emisor->emiid,
                'evesuc'      => $puntoVenta->pvsuc,
                'evepdv'      => $puntoVenta->pvpdv,
                'evecod'      => $codigoMotivo,
                'evedesc'     => $descripcion,
                'eveini'      => $inicio,
                'evefin'      => $fin,
                'evecufd'     => $cufdActual->scovalor,
                'evecufdctrl' => $cufdActual->scocodctrl,
                'eveest'      => EventosSignificativo::ESTADO_ACTIVO,
            ]);
        });

        try {
            $this->reconciliar($evento, $emisor);
        } catch (Throwable $e) {
            Log::error("Evento manual #{$evento->eveid}: fallo al intentar registrar de inmediato — " . $e->getMessage());
        }

        return $evento->refresh();
    }

    /**
     * Cierra el evento activo, lo registra ante el SIAT y envía el paquete
     * con las facturas offline acopladas. Reanudable y protegido contra concurrencia.
     */
    public function reconciliar(EventosSignificativo $evento, Emisor $emisor): bool
    {
        $lock = Cache::lock("siat:reconciliar:evento:{$evento->eveid}", 120);
        if (!$lock->get()) {
            Log::info("Contingencia emisor {$emisor->eminit}: evento {$evento->eveid} ya está siendo reconciliado por otro proceso.");
            return false;
        }

        try {
            $evento->refresh();

            if ($evento->evecodrec && $evento->evecodrecpaq) {
                return false;
            }

            $facturas = $evento->facturas()
                ->where('facsiatest', Factura::SIAT_OFFLINE)
                ->whereNull('faccafc')
                ->orderBy('facid')
                ->get();

            $siat = $this->crearSiatService($emisor, $evento->evesuc, $evento->evepdv);

            $cuis = $siat->getActiveCuis();
            if (!$cuis) {
                Log::error("Contingencia emisor {$emisor->eminit}: sin CUIS para reconciliar evento {$evento->eveid}.");
                return false;
            }

            $cufdActual = $siat->getActiveCufd();
            if (!$cufdActual) {
                Log::error("Contingencia emisor {$emisor->eminit}: sin CUFD vigente para reconciliar evento {$evento->eveid}.");
                return false;
            }

            $registradoAhora = false;

            if ($evento->evecodrec) {
                Log::info("Contingencia emisor {$emisor->eminit}: evento {$evento->eveid} ya registrado (codigoRecepcion={$evento->evecodrec}), reintentando solo el envío del paquete.");
            } else {
                $inicio = $evento->eveini;
                $fin = $facturas->max('fachora') ?? $evento->evefin ?? now();

                if ($fin->lessThanOrEqualTo($inicio)) {
                    $fin = $inicio->copy()->addSecond();
                }

                $registro = $siat->registrarEventoSignificativo(
                    $cuis,
                    $cufdActual->scovalor,
                    $evento->evecod,
                    $evento->evedesc,
                    $inicio,
                    $fin,
                    $evento->evecufd
                );

                if (!($registro['success'] ?? false)) {
                    Log::error("Contingencia emisor {$emisor->eminit}: no se pudo registrar el evento {$evento->eveid} ante el SIAT. "
                        . ($registro['mensaje'] ?? ''));
                    return false;
                }

                $evento->update([
                    'eveest'    => EventosSignificativo::ESTADO_CERRADO,
                    'evefin'    => $fin,
                    'evecodrec' => $registro['codigoRecepcion'],
                ]);
                $registradoAhora = true;
            }

            if ($facturas->isEmpty()) {
                return $registradoAhora;
            }

            // Advertir si existen sectores/tipos mezclados o se excede el tope de 500 facturas del SIN.
            $combinaciones = $facturas
                ->map(fn (Factura $f) => ((int) ($f->facdocsec ?? Factura::SECTOR_COMPRA_VENTA)) . ':' . ((int) ($f->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)))
                ->unique();

            if ($combinaciones->count() > 1) {
                Log::warning("Contingencia emisor {$emisor->eminit}: evento {$evento->eveid} mezcla múltiples sectores/tipos ({$combinaciones->implode(', ')}) en un mismo paquete offline.");
            }

            if ($facturas->count() > self::MAX_FACTURAS_POR_PAQUETE) {
                Log::warning("Contingencia emisor {$emisor->eminit}: evento {$evento->eveid} tiene {$facturas->count()} facturas offline (supera el límite SIN de " . self::MAX_FACTURAS_POR_PAQUETE . " por paquete).");
            }

            // --- Empaquetar solo facturas con XML legible ---
            $paquete      = [];
            $empaquetadas = [];
            $primeraFactura = null;

            foreach ($facturas as $factura) {
                $xml = $this->leerXmlFactura($factura, 'Contingencia');
                if ($xml === null) {
                    continue;
                }

                $paquete[]      = ['cuf' => $factura->faccuf, 'xml' => $xml];
                $empaquetadas[] = $factura;
                $primeraFactura ??= $factura;
            }

            if (empty($paquete)) {
                Log::error("Contingencia emisor {$emisor->eminit}: evento {$evento->eveid} registrado pero sin XML válidos para empaquetar.");
                return false;
            }

            $builder = new SiatOfflinePackageBuilder();
            $armado  = $builder->construir($paquete);

            $envio = $siat->enviarPaqueteOffline(
                $cuis,
                $cufdActual->scovalor,
                $armado['archivo'],
                now()->format('Y-m-d\TH:i:s.v'),
                $armado['hash'],
                $armado['cantidad'],
                (string) $evento->evecodrec,
                null,
                (int) ($primeraFactura?->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
                Factura::EMISION_OFFLINE,
                (int) ($primeraFactura?->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)
            );

            if (($envio['status'] ?? null) !== 'received') {
                Log::error("Contingencia emisor {$emisor->eminit}: paquete del evento {$evento->eveid} no fue recibido. "
                    . ($envio['mensaje'] ?? ''));
                return false;
            }

            DB::transaction(function () use ($evento, $envio, $empaquetadas) {
                $evento->update(['evecodrecpaq' => $envio['codigoRecepcion']]);

                foreach ($empaquetadas as $indice => $factura) {
                    $factura->update([
                        'facnumeroarchivo' => $indice + 1,
                        'facsiatest'       => Factura::SIAT_EMPAQUETADA,
                    ]);
                }
            });

            Log::info("Contingencia emisor {$emisor->eminit}: evento {$evento->eveid} reconciliado, "
                . "paquete {$envio['codigoRecepcion']} enviado con {$armado['cantidad']} factura(s).");

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Consulta el resultado de validación de un paquete ya enviado y
     * actualiza el estado final de sus facturas.
     */
    public function validar(EventosSignificativo $evento, Emisor $emisor): string
    {
        if (!$evento->evecodrecpaq) {
            throw new Exception("El evento {$evento->eveid} no tiene un paquete enviado que validar.");
        }

        $siat = $this->crearSiatService($emisor, $evento->evesuc, $evento->evepdv);
        $cuis = $siat->getActiveCuis();
        $cufd = $siat->getActiveCufd();

        if (!$cuis || !$cufd) {
            throw new Exception('Sin CUIS/CUFD vigente para validar el paquete.');
        }

        $facturas = Factura::where('faceveid', $evento->eveid)
            ->where('facsiatest', Factura::SIAT_EMPAQUETADA)
            ->whereNull('faccafc')
            ->get();

        $primeraFactura = $facturas->first();

        $resultado = $siat->validarPaqueteOffline(
            $cuis,
            $cufd->scovalor,
            (string) $evento->evecodrecpaq,
            (int) ($primeraFactura?->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
            Factura::EMISION_OFFLINE,
            (int) ($primeraFactura?->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)
        );

        $this->aplicarResultadoValidacion($facturas, $resultado, new NotificacionFacturaService());

        return $resultado['status'];
    }

    /**
     * Aplica el resultado de validación a las facturas de un paquete.
     */
    private function aplicarResultadoValidacion($facturas, array $resultado, NotificacionFacturaService $notificacion): void
    {
        switch ($resultado['status']) {
            case 'accepted':
                $facturas->each(function (Factura $f) use ($notificacion) {
                    $f->update(['facsiatest' => Factura::SIAT_ACEPTADA]);
                    $notificacion->notificarSiCorresponde($f);
                });
                break;

            case 'rejected':
                $archivosConError = collect($resultado['mensajes'] ?? [])
                    ->filter(fn ($m) => !$m['advertencia'] && $m['numeroArchivo'] !== null)
                    ->pluck('numeroArchivo')
                    ->unique();

                if ($archivosConError->isEmpty()) {
                    $facturas->each(fn (Factura $f) => $f->update(['facsiatest' => Factura::SIAT_RECHAZADA]));
                    break;
                }

                $facturas->each(function (Factura $f) use ($archivosConError, $notificacion) {
                    if ($f->facnumeroarchivo === null || $archivosConError->contains($f->facnumeroarchivo)) {
                        $f->update(['facsiatest' => Factura::SIAT_RECHAZADA]);
                        return;
                    }
                    $f->update(['facsiatest' => Factura::SIAT_ACEPTADA]);
                    $notificacion->notificarSiCorresponde($f);
                });
                break;

            // 'observed' / 'processing' / 'offline': se dejan en empaquetada para reintentar después.
        }
    }

    /**
     * Empaqueta y envía las facturas CAFC pendientes acopladas a un evento
     * YA REGISTRADO. Agrupa por (código CAFC, sector, tipo factura) y divide
     * en lotes de hasta 500 facturas conforme al límite del SIN.
     */
    public function enviarPaqueteCafc(EventosSignificativo $evento, Emisor $emisor): bool
    {
        $lock = Cache::lock("siat:paquete-cafc:evento:{$evento->eveid}", 120);
        if (!$lock->get()) {
            Log::info("Contingencia CAFC emisor {$emisor->eminit}: evento {$evento->eveid} ya está enviando paquete CAFC en otro proceso.");
            return false;
        }

        try {
            $evento->refresh();

            if (!$evento->evecodrec) {
                Log::error("Contingencia CAFC emisor {$emisor->eminit}: evento {$evento->eveid} todavía no está registrado ante el SIAT, no se puede enviar el paquete CAFC.");
                return false;
            }

            $facturas = Factura::where('faceveid', $evento->eveid)
                ->where('facsiatest', Factura::SIAT_OFFLINE)
                ->whereNotNull('faccafc')
                ->orderBy('facid')
                ->get();

            if ($facturas->isEmpty()) {
                return false;
            }

            $siat = $this->crearSiatService($emisor, $evento->evesuc, $evento->evepdv);

            $cuis = $siat->getActiveCuis();
            $cufdActual = $siat->getActiveCufd();
            if (!$cuis || !$cufdActual) {
                Log::error("Contingencia CAFC emisor {$emisor->eminit}: sin CUIS/CUFD vigente para enviar el paquete del evento {$evento->eveid}.");
                return false;
            }

            $grupos = $facturas->groupBy(fn (Factura $f) => implode('|', [
                $f->faccafc,
                (int) ($f->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
                (int) ($f->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL),
            ]));

            $builder = new SiatOfflinePackageBuilder();
            $algunEnviado = false;

            foreach ($grupos as $grupo) {
                foreach ($grupo->chunk(self::MAX_FACTURAS_POR_PAQUETE) as $lote) {
                    $paquete        = [];
                    $empaquetadas   = [];
                    $primeraFactura = null;

                    foreach ($lote as $factura) {
                        $xml = $this->leerXmlFactura($factura, 'Contingencia CAFC');
                        if ($xml === null) {
                            continue;
                        }

                        $paquete[]      = ['cuf' => $factura->faccuf, 'xml' => $xml];
                        $empaquetadas[] = $factura;
                        $primeraFactura ??= $factura;
                    }

                    if (empty($paquete) || !$primeraFactura) {
                        Log::error("Contingencia CAFC emisor {$emisor->eminit}: lote del evento {$evento->eveid} sin XML válidos para empaquetar.");
                        continue;
                    }

                    $armado = $builder->construir($paquete);

                    $envio = $siat->enviarPaqueteOffline(
                        $cuis,
                        $cufdActual->scovalor,
                        $armado['archivo'],
                        now()->format('Y-m-d\TH:i:s.v'),
                        $armado['hash'],
                        $armado['cantidad'],
                        (string) $evento->evecodrec,
                        $primeraFactura->faccafc,
                        (int) ($primeraFactura->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
                        Factura::EMISION_OFFLINE,
                        (int) ($primeraFactura->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)
                    );

                    if (($envio['status'] ?? null) !== 'received') {
                        Log::error("Contingencia CAFC emisor {$emisor->eminit}: paquete del evento {$evento->eveid} no fue recibido. "
                            . ($envio['mensaje'] ?? ''));
                        continue;
                    }

                    $paqueteCafc = DB::transaction(function () use ($evento, $envio, $armado, $empaquetadas) {
                        $paqueteCafc = PaqueteCafc::create([
                            'eveid'       => $evento->eveid,
                            'paqcodrec'   => $envio['codigoRecepcion'],
                            'paqcantidad' => $armado['cantidad'],
                        ]);

                        foreach ($empaquetadas as $indice => $factura) {
                            $factura->update([
                                'facsiatest'       => Factura::SIAT_EMPAQUETADA,
                                'facnumeroarchivo' => $indice + 1,
                                'facpaquetecafcid' => $paqueteCafc->paqid,
                            ]);
                        }

                        return $paqueteCafc;
                    });

                    $algunEnviado = true;
                    Log::info("Contingencia CAFC emisor {$emisor->eminit}: evento {$evento->eveid}, "
                        . "paquete CAFC #{$paqueteCafc->paqid} ({$envio['codigoRecepcion']}) enviado con {$armado['cantidad']} factura(s).");
                }
            }

            return $algunEnviado;
        } finally {
            $lock->release();
        }
    }

    /**
     * Consulta el resultado de validación de un paquete CAFC puntual.
     */
    public function validarCafc(PaqueteCafc $paqueteCafc, Emisor $emisor): string
    {
        $evento = $paqueteCafc->evento;
        if (!$evento) {
            throw new Exception("El paquete CAFC #{$paqueteCafc->paqid} no tiene un evento significativo asociado.");
        }

        $siat = $this->crearSiatService($emisor, $evento->evesuc, $evento->evepdv);
        $cuis = $siat->getActiveCuis();
        $cufd = $siat->getActiveCufd();

        if (!$cuis || !$cufd) {
            throw new Exception('Sin CUIS/CUFD vigente para validar el paquete CAFC.');
        }

        $facturas = $paqueteCafc->facturas()
            ->where('facsiatest', Factura::SIAT_EMPAQUETADA)
            ->get();

        $primeraFactura = $facturas->first();

        $resultado = $siat->validarPaqueteOffline(
            $cuis,
            $cufd->scovalor,
            $paqueteCafc->paqcodrec,
            (int) ($primeraFactura?->facdocsec ?? Factura::SECTOR_COMPRA_VENTA),
            Factura::EMISION_OFFLINE,
            (int) ($primeraFactura?->factipfac ?? Factura::TIPO_CON_CREDITO_FISCAL)
        );

        $this->aplicarResultadoValidacion($facturas, $resultado, new NotificacionFacturaService());

        if (in_array($resultado['status'], ['accepted', 'rejected'], true)) {
            $paqueteCafc->update(['paqestado' => $resultado['status']]);
        }

        return $resultado['status'];
    }

    private function leerXmlFactura(Factura $factura, string $contexto): ?string
    {
        if (!$factura->facxmlpath || !Storage::disk('local')->exists($factura->facxmlpath)) {
            Log::error("{$contexto}: factura #{$factura->facnro} sin XML guardado, se omite del paquete.");
            return null;
        }

        $contenido = Storage::disk('local')->get($factura->facxmlpath);
        $xml = is_string($contenido) ? @gzdecode($contenido) : false;

        if (!is_string($xml) || $xml === '') {
            Log::error("{$contexto}: factura #{$factura->facnro} tiene XML corrupto o ilegible ({$factura->facxmlpath}), se omite del paquete.");
            return null;
        }

        return $xml;
    }

    private function crearSiatService(Emisor $emisor, int $branchCode, int $posCode): SiatService
    {
        return app()->makeWith(SiatService::class, [
            'emisor'     => $emisor,
            'branchCode' => $branchCode,
            'posCode'    => $posCode,
        ]);
    }
}