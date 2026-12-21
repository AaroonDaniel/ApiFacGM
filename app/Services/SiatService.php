<?php

namespace App\Services;

use App\Models\Emisor;
use App\Models\SiatCodigo;
use App\Models\SiatTransaccion;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SoapClient;
use SoapFault;
use Throwable;

class SiatService
{
    protected Emisor $emisor;

    protected string $token;
    protected string $systemCode;
    protected string $nit;
    protected int $branchCode;
    protected int $posCode;
    protected int $environment;
    protected int $modality;

    protected string $baseUrl;
    protected int $timeout;

    /**
     * Se construye POR EMISOR (el token es compartido por NIT, sale de la
     * fila `emisores`, no de config/siat.php) y opcionalmente por un punto
     * de venta específico — si no se indica, usa el (0,0) del emisor.
     */
    public function __construct(Emisor $emisor, ?int $branchCode = null, ?int $posCode = null)
    {
        $this->emisor      = $emisor;

        $this->token       = $emisor->emitoken;   // descifrado automáticamente por el cast
        $this->systemCode  = $emisor->emisis;
        $this->nit         = $emisor->eminit;
        $this->branchCode  = $branchCode ?? $emisor->emisuc;
        $this->posCode     = $posCode ?? $emisor->emipdv;
        $this->environment = $emisor->emiamb;
        $this->modality    = $emisor->emimod;

        $this->timeout = (int) config('siat.timeout', 10);

        $urls = config('siat.ambiente_urls');
        $this->baseUrl = $urls[$this->environment] ?? $urls[Emisor::AMBIENTE_PILOTO];
    }

    /**
     * Crea el cliente SOAP. Pre-descarga el WSDL a disco de forma atómica
     * para resolver SSL/apikey/timeout, y el SoapClient solo lee el archivo local.
     */
    private function getSoapClient(string $endpoint): SoapClient
    {
        $url       = $this->baseUrl . $endpoint . '?wsdl';
        $verifySsl = (bool) config('siat.verify_ssl', true);

        $cacheDir = config('siat.wsdl_cache_dir', storage_path('app/siat/wsdl'));
        $ttl      = (int) config('siat.wsdl_cache_ttl', 3600);

        if (!is_dir($cacheDir) && !mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            throw new SoapFault('CLIENT', "No se pudo crear el directorio de caché WSDL: {$cacheDir}");
        }

        $wsdlFile   = $cacheDir . DIRECTORY_SEPARATOR . md5($url . $this->token) . '.wsdl';
        $needsFetch = !file_exists($wsdlFile) || (time() - filemtime($wsdlFile)) > $ttl;

        if ($needsFetch) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => ['apikey: TokenApi ' . $this->token],
                CURLOPT_CONNECTTIMEOUT => $this->timeout,
                CURLOPT_TIMEOUT        => $this->timeout * 2,
                CURLOPT_SSL_VERIFYPEER => $verifySsl,
                CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT      => 'pasarela-facturacion/1.0',
            ]);

            $body     = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            curl_close($ch);

            $esWsdlValido = is_string($body)
                && $httpCode === 200
                && $body !== ''
                && (str_contains($body, '<definitions') || str_contains($body, ':definitions'));

            if (!$esWsdlValido) {
                if (file_exists($wsdlFile)) {
                    Log::warning("WSDL no descargable o inválido ({$httpCode} {$curlErr}); usando caché previa.");
                } else {
                    throw new SoapFault(
                        'HTTP',
                        "No se pudo descargar el WSDL de {$url}. HTTP {$httpCode}. cURL: {$curlErr}."
                    );
                }
            } else {
                $tmpFile = $wsdlFile . '.' . uniqid('', true) . '.tmp';
                if (file_put_contents($tmpFile, $body, LOCK_EX) !== false) {
                    if (!@rename($tmpFile, $wsdlFile)) {
                        @unlink($tmpFile);
                    }
                }
            }
        }

        $context = stream_context_create([
            'http'  => ['header' => "apikey: TokenApi " . $this->token, 'timeout' => $this->timeout],
            'https' => ['header' => "apikey: TokenApi " . $this->token, 'timeout' => $this->timeout],
            'ssl'   => [
                'verify_peer'       => $verifySsl,
                'verify_peer_name'  => $verifySsl,
                'allow_self_signed' => !$verifySsl,
            ],
        ]);

        return new SoapClient($wsdlFile, [
            'stream_context'     => $context,
            'cache_wsdl'         => WSDL_CACHE_NONE,
            'trace'              => true,
            'exceptions'         => true,
            'connection_timeout' => $this->timeout,
            'location'           => $this->baseUrl . $endpoint,
        ]);
    }

    /**
     * Parámetros base que casi todas las peticiones del SIAT necesitan.
     */
    private function getBaseParameters(bool $includeModality = true): array
    {
        $params = [
            'codigoAmbiente'   => $this->environment,
            'codigoPuntoVenta' => $this->posCode,
            'codigoSistema'    => $this->systemCode,
            'codigoSucursal'   => $this->branchCode,
            'nit'              => $this->nit,
        ];

        if ($includeModality) {
            $params['codigoModalidad'] = $this->modality;
        }

        return $params;
    }

    /**
     * Detecta si un SoapFault es caída de red (dispara modo offline)
     * vs. un rechazo lógico del SIAT.
     */
    private function isNetworkFailure(SoapFault $fault): bool
    {
        $msg = strtolower($fault->getMessage());
        $signals = [
            'could not connect',
            'timed out',
            'timeout',
            'failed to load external entity',
            'connection refused',
            'name or service not known',
            'could not resolve host',
            'temporary failure in name resolution',
            'ssl',
            'could not fetch http headers',
            'no se pudo descargar el wsdl',
            'http 500',
            'http 502',
            'http 503',
            'http 504',
        ];

        foreach ($signals as $s) {
            if (str_contains($msg, $s)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Audita cada llamada real al SIAT. Nunca debe romper el flujo
     * principal: un fallo al guardar el log solo se registra en el log
     * de aplicación, no se propaga.
     */
    private function registrarTransaccion(
        string $servicio,
        array $peticion,
        mixed $respuesta,
        string $estado,
        ?int $facturaId = null
    ): void {
        try {
            $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

            SiatTransaccion::create([
                'emiid'    => $this->emisor->emiid,
                'stxfacid' => $facturaId,
                'stxserv'  => $servicio,
                'stxpet'   => json_encode($this->sanitizarBinariosParaLog($peticion), $flags) ?: '{}',
                'stxresp'  => is_string($respuesta) ? $respuesta : (json_encode($respuesta, $flags) ?: '{}'),
                'stxest'   => $estado,
                'stxfch'   => now(),
            ]);
        } catch (Throwable $e) {
            Log::error("No se pudo registrar la transacción SIAT ({$servicio}): " . $e->getMessage());
        }
    }

    /**
     * Reemplaza campos binarios (ej. 'archivo', gzip crudo) por un
     * placeholder legible antes de loguear.
     */
    private function sanitizarBinariosParaLog(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->sanitizarBinariosParaLog($value);
            } elseif ($key === 'archivo' && is_string($value)) {
                $data[$key] = '<binario, ' . strlen($value) . ' bytes>';
            }
        }
        return $data;
    }

    // ==========================================
    // COMUNICACIÓN Y CÓDIGOS (CUIS / CUFD)
    // ==========================================

    public function verifyCommunication(): array
    {
        try {
            $client = $this->getSoapClient('FacturacionCodigos');
            $result = $client->verificarComunicacion();
            $this->registrarTransaccion('verificarComunicacion', [], $result, SiatTransaccion::ESTADO_EXITO);
            return ['success' => true, 'message' => 'Comunicación Exitosa', 'data' => $result];
        } catch (SoapFault $fault) {
            Log::error('SIAT verifyCommunication: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'verificarComunicacion',
                [],
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return ['success' => false, 'message' => $fault->getMessage(), 'offline' => $offline];
        }
    }

    /**
     * Obtiene el CUIS del emisor+ambiente+sucursal+PDV.
     * Con $forzarSoap = true consulta directamente al SIAT (usado por renovación).
     */
    public function getCuis(bool $forzarSoap = false): array
    {
        if (!$forzarSoap) {
            $cuisLocal = SiatCodigo::query()
                ->where('emiid', $this->emisor->emiid)
                ->where('scotipo', SiatCodigo::TIPO_CUIS)
                ->where('scoamb', $this->environment)
                ->where('scosuc', $this->branchCode)
                ->where('scopdv', $this->posCode)
                ->where('scoest', true)
                ->where('scoven', '>', now())
                ->latest('scoemi')
                ->first();

            if ($cuisLocal) {
                return [
                    'success'       => true,
                    'codigo'        => $cuisLocal->scovalor,
                    'fechaVigencia' => $cuisLocal->scoven?->toIso8601String(),
                ];
            }
        }

        $params = ['SolicitudCuis' => $this->getBaseParameters()];
        try {
            $client   = $this->getSoapClient('FacturacionCodigos');
            $response = $client->cuis($params);
            $r        = $response->RespuestaCuis ?? null;

            $transaccionOk = $r && !empty($r->transaccion) && !empty($r->codigo);
            $cuisYaVigente = $r && !empty($r->codigo) && $this->contieneCodigoMensaje($r, 980);

            if ($transaccionOk || $cuisYaVigente) {
                $this->registrarTransaccion('cuis', $params, $response, SiatTransaccion::ESTADO_EXITO);
                return [
                    'success'       => true,
                    'codigo'        => $r->codigo,
                    'fechaVigencia' => $r->fechaVigencia ?? null,
                ];
            }

            $this->registrarTransaccion('cuis', $params, $response, SiatTransaccion::ESTADO_RECHAZO);
            return [
                'success'  => false,
                'error'    => 'Rechazado por SIAT',
                'mensaje'  => $this->extractSiatMessage($r),
                'detalles' => $r->mensajesList ?? 'Error desconocido',
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT getCuis: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'cuis',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return [
                'success' => false,
                'error'   => 'Fallo de conexión SOAP',
                'mensaje' => $fault->getMessage(),
                'offline' => $offline,
            ];
        }
    }

    public function getCufd(string $cuis): array
    {
        $params = ['SolicitudCufd' => array_merge($this->getBaseParameters(), ['cuis' => $cuis])];
        try {
            $client   = $this->getSoapClient('FacturacionCodigos');
            $response = $client->cufd($params);
            $r        = $response->RespuestaCufd ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('cufd', $params, $response, SiatTransaccion::ESTADO_EXITO);
                return [
                    'success'       => true,
                    'codigo'        => $r->codigo,
                    'codigoControl' => $r->codigoControl,
                    'fechaVigencia' => $r->fechaVigencia,
                ];
            }

            $this->registrarTransaccion('cufd', $params, $response, SiatTransaccion::ESTADO_RECHAZO);
            return [
                'success'  => false,
                'error'    => 'Rechazado por SIAT',
                'mensaje'  => $this->extractSiatMessage($r),
                'detalles' => $r->mensajesList ?? 'Error desconocido',
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT getCufd: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'cufd',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return [
                'success' => false,
                'error'   => 'Fallo de conexión SOAP',
                'mensaje' => $fault->getMessage(),
                'offline' => $offline,
            ];
        }
    }

    // ==========================================
    // PERSISTENCIA DE CÓDIGOS (por emisor)
    // ==========================================

    /**
     * Guarda una credencial de forma atómica serializando por emisor para
     * evitar colisiones sobre el índice único parcial en PostgreSQL.
     */
    private function storeCredential(string $type, string $code, ?string $controlCode, $issuedAt, $expiresAt): SiatCodigo
    {
        return DB::transaction(function () use ($type, $code, $controlCode, $issuedAt, $expiresAt) {
            // Serializa renovaciones concurrentes del mismo emisor.
            Emisor::whereKey($this->emisor->emiid)->lockForUpdate()->first();

            SiatCodigo::query()
                ->where('emiid', $this->emisor->emiid)
                ->where('scotipo', $type)
                ->where('scoamb', $this->environment)
                ->where('scosuc', $this->branchCode)
                ->where('scopdv', $this->posCode)
                ->where('scoest', true)
                ->update(['scoest' => false]);

            return SiatCodigo::create([
                'emiid'      => $this->emisor->emiid,
                'scotipo'    => $type,
                'scovalor'   => $code,
                'scocodctrl' => $controlCode,
                'scoamb'     => $this->environment,
                'scosuc'     => $this->branchCode,
                'scopdv'     => $this->posCode,
                'scoemi'     => $issuedAt,
                'scoven'     => $expiresAt,
                'scoest'     => true,
            ]);
        });
    }

    /**
     * CUIS vigente del emisor; si no hay, lo pide al SIAT y lo persiste.
     */
    public function getActiveCuis(): ?string
    {
        $cred = SiatCodigo::query()
            ->where('emiid', $this->emisor->emiid)
            ->where('scotipo', SiatCodigo::TIPO_CUIS)
            ->where('scoamb', $this->environment)
            ->where('scosuc', $this->branchCode)
            ->where('scopdv', $this->posCode)
            ->where('scoest', true)
            ->where('scoven', '>', now())
            ->latest('scoemi')
            ->first();

        if ($cred) {
            return $cred->scovalor;
        }

        $response = $this->getCuis(true);
        if (!($response['success'] ?? false)) {
            Log::error("SIAT: no se pudo renovar CUIS para emisor {$this->emisor->eminit} (suc {$this->branchCode}, PDV {$this->posCode}). "
                . ($response['mensaje'] ?? $response['error'] ?? ''));
            return null;
        }

        $vigencia = !empty($response['fechaVigencia'])
            ? Carbon::parse($response['fechaVigencia'])
            : now()->addMonths(11);

        try {
            $cred = $this->storeCredential(
                SiatCodigo::TIPO_CUIS,
                $response['codigo'],
                null,
                now(),
                $vigencia
            );
            return $cred->scovalor;
        } catch (Throwable $e) {
            Log::error('SIAT: fallo al persistir CUIS. ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Renueva el CUIS de forma proactiva si está por vencer dentro de
     * $diasAviso días (o si ya no hay uno vigente).
     *
     * @return array{renovado: bool, vigente_hasta: ?string, error?: string}
     */
    public function renovarCuisSiProximoAExpirar(int $diasAviso = 30): array
    {
        $cuis = SiatCodigo::query()
            ->where('emiid', $this->emisor->emiid)
            ->where('scotipo', SiatCodigo::TIPO_CUIS)
            ->where('scoamb', $this->environment)
            ->where('scosuc', $this->branchCode)
            ->where('scopdv', $this->posCode)
            ->where('scoest', true)
            ->latest('scoemi')
            ->first();

        $vigente = $cuis && $cuis->scoven->isFuture();

        if ($vigente) {
            $diasRestantes = (int) now()->diffInDays($cuis->scoven);
            if ($diasRestantes > $diasAviso) {
                return ['renovado' => false, 'vigente_hasta' => $cuis->scoven->toDateString()];
            }
            Log::warning("SIAT: CUIS del emisor {$this->emisor->eminit} (suc {$this->branchCode}, PDV {$this->posCode}) "
                . "vence en {$diasRestantes} día(s) ({$cuis->scoven->toDateString()}); renovando proactivamente.");
        } else {
            Log::warning("SIAT: emisor {$this->emisor->eminit} (suc {$this->branchCode}, PDV {$this->posCode}) sin CUIS vigente; renovando.");
        }

        $response = $this->getCuis(true);
        if (!($response['success'] ?? false)) {
            $mensaje = "No se pudo renovar el CUIS del emisor {$this->emisor->eminit} (suc {$this->branchCode}, PDV {$this->posCode}).";
            Log::critical($mensaje . ' ' . ($response['mensaje'] ?? $response['error'] ?? ''));
            return ['renovado' => false, 'vigente_hasta' => $cuis?->scoven?->toDateString(), 'error' => $mensaje];
        }

        // Si el SIN devolvió exactamente el mismo CUIS vigente (código 980), no fingimos renovación nueva.
        if ($vigente && $cuis->scovalor === $response['codigo']) {
            if (!empty($response['fechaVigencia'])) {
                $cuis->update(['scoven' => Carbon::parse($response['fechaVigencia'])]);
            }
            return ['renovado' => false, 'vigente_hasta' => $cuis->fresh()->scoven->toDateString()];
        }

        $vigencia = !empty($response['fechaVigencia'])
            ? Carbon::parse($response['fechaVigencia'])
            : now()->addMonths(11);

        try {
            $nuevo = $this->storeCredential(SiatCodigo::TIPO_CUIS, $response['codigo'], null, now(), $vigencia);
            return ['renovado' => true, 'vigente_hasta' => $nuevo->scoven->toDateString()];
        } catch (Throwable $e) {
            Log::error('SIAT: fallo al persistir la renovación proactiva del CUIS. ' . $e->getMessage());
            return ['renovado' => false, 'vigente_hasta' => $cuis?->scoven?->toDateString(), 'error' => $e->getMessage()];
        }
    }

    /**
     * CUFD vigente del emisor (modelo SiatCodigo); si no hay o está a menos
     * de $margenMinutos de vencer, lo renueva.
     */
    public function getActiveCufd(int $margenMinutos = 5): ?SiatCodigo
    {
        $limiteVigencia = Carbon::now()->addMinutes(max(0, $margenMinutos));

        $cufd = SiatCodigo::query()
            ->where('emiid', $this->emisor->emiid)
            ->where('scotipo', SiatCodigo::TIPO_CUFD)
            ->where('scoamb', $this->environment)
            ->where('scosuc', $this->branchCode)
            ->where('scopdv', $this->posCode)
            ->where('scoest', true)
            ->where('scoven', '>', $limiteVigencia)
            ->latest('scoven')
            ->first();

        if ($cufd) {
            return $cufd;
        }

        $cuis = $this->getActiveCuis();
        if (!$cuis) {
            Log::error("SIAT getActiveCufd: sin CUIS para renovar CUFD (emisor {$this->emisor->eminit}, suc {$this->branchCode}, PDV {$this->posCode}).");
            return null;
        }

        $response = $this->getCufd($cuis);
        if (empty($response['success']) || empty($response['fechaVigencia'])) {
            $detalle = $response['mensaje'] ?? $response['error'] ?? 'respuesta sin fechaVigencia';
            Log::error("SIAT getActiveCufd: fallo al renovar CUFD (emisor {$this->emisor->eminit}, suc {$this->branchCode}, PDV {$this->posCode}): {$detalle}");
            return null;
        }

        try {
            return $this->storeCredential(
                SiatCodigo::TIPO_CUFD,
                $response['codigo'],
                $response['codigoControl'],
                Carbon::now(),
                Carbon::parse($response['fechaVigencia'])
            );
        } catch (Throwable $e) {
            Log::error('SIAT: fallo al persistir CUFD. ' . $e->getMessage());
            return null;
        }
    }

    // ==========================================
    // ENVÍO DE FACTURA
    // ==========================================

    /**
     * Envía la factura al SIAT (online). Devuelve estado normalizado:
     * status: 'accepted' | 'rejected' | 'offline'
     */
    public function receiveInvoice(
        string $cuis,
        string $cufd,
        string $archive,
        string $issueDate,
        string $hashArchive,
        ?int $facturaId = null,
        int $codigoDocumentoSector = 1,
        int $codigoEmision = 1,
        int $tipoFacturaDocumento = 1,
    ): array {
        $params = ['SolicitudServicioRecepcionFactura' => array_merge($this->getBaseParameters(), [
            'codigoDocumentoSector' => $codigoDocumentoSector,
            'codigoEmision'         => $codigoEmision,
            'tipoFacturaDocumento'  => $tipoFacturaDocumento,
            'cuis'                  => $cuis,
            'cufd'                  => $cufd,
            'archivo'               => $archive,
            'fechaEnvio'            => $issueDate,
            'hashArchivo'           => $hashArchive,
        ])];

        try {
            $client   = $this->getSoapClient($this->resolverServicioFacturacion($codigoDocumentoSector));
            $response = $client->recepcionFactura($params);
            $r = $response->RespuestaServicioFacturacion ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('recepcionFactura', $params, $response, SiatTransaccion::ESTADO_EXITO, $facturaId);
                return [
                    'status'          => 'accepted',
                    'codigoRecepcion' => $r->codigoRecepcion ?? null,
                    'mensaje'         => 'Factura recibida por el SIAT',
                    'raw'             => $response,
                ];
            }

            $this->registrarTransaccion('recepcionFactura', $params, $response, SiatTransaccion::ESTADO_RECHAZO, $facturaId);
            return [
                'status'          => 'rejected',
                'codigoRecepcion' => null,
                'mensaje'         => $this->extractSiatMessage($r),
                'raw'             => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT receiveInvoice: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'recepcionFactura',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO,
                $facturaId
            );
            return [
                'status'          => $offline ? 'offline' : 'rejected',
                'codigoRecepcion' => null,
                'mensaje'         => $fault->getMessage(),
                'raw'             => null,
            ];
        }
    }

    /**
     * Anula una factura ya aceptada por el SIAT.
     * status: 'accepted' | 'rejected' | 'offline'
     */
    public function anularFactura(
        string $cuis,
        string $cufd,
        string $cuf,
        int $codigoMotivo,
        ?int $facturaId = null,
        int $codigoDocumentoSector = 1,
        int $codigoEmision = 1,
        int $tipoFacturaDocumento = 1,
    ): array {
        $params = ['SolicitudServicioAnulacionFactura' => array_merge($this->getBaseParameters(), [
            'codigoDocumentoSector' => $codigoDocumentoSector,
            'codigoEmision'         => $codigoEmision,
            'tipoFacturaDocumento'  => $tipoFacturaDocumento,
            'cuis'                  => $cuis,
            'cufd'                  => $cufd,
            'cuf'                   => $cuf,
            'codigoMotivo'          => $codigoMotivo,
        ])];

        try {
            $client   = $this->getSoapClient($this->resolverServicioFacturacion($codigoDocumentoSector));
            $response = $client->anulacionFactura($params);
            $r = $response->RespuestaServicioFacturacion ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('anulacionFactura', $params, $response, SiatTransaccion::ESTADO_EXITO, $facturaId);
                return ['status' => 'accepted', 'mensaje' => 'Factura anulada ante el SIAT', 'raw' => $response];
            }

            $this->registrarTransaccion('anulacionFactura', $params, $response, SiatTransaccion::ESTADO_RECHAZO, $facturaId);
            return ['status' => 'rejected', 'mensaje' => $this->extractSiatMessage($r), 'raw' => $response];
        } catch (SoapFault $fault) {
            Log::error('SIAT anularFactura: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'anulacionFactura',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO,
                $facturaId
            );
            return [
                'status'  => $offline ? 'offline' : 'rejected',
                'mensaje' => $fault->getMessage(),
                'raw'     => null,
            ];
        }
    }

    /**
     * Revierte una anulación hecha por error.
     */
    public function reversionAnulacionFactura(
        string $cuis,
        string $cufd,
        string $cuf,
        ?int $facturaId = null,
        int $codigoDocumentoSector = 1,
        int $codigoEmision = 1,
        int $tipoFacturaDocumento = 1,
    ): array {
        $params = ['SolicitudServicioReversionAnulacionFactura' => array_merge($this->getBaseParameters(), [
            'codigoDocumentoSector' => $codigoDocumentoSector,
            'codigoEmision'         => $codigoEmision,
            'tipoFacturaDocumento'  => $tipoFacturaDocumento,
            'cuis'                  => $cuis,
            'cufd'                  => $cufd,
            'cuf'                   => $cuf,
        ])];

        try {
            $client   = $this->getSoapClient($this->resolverServicioFacturacion($codigoDocumentoSector));
            $response = $client->reversionAnulacionFactura($params);
            $r = $response->RespuestaServicioFacturacion ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('reversionAnulacionFactura', $params, $response, SiatTransaccion::ESTADO_EXITO, $facturaId);
                return ['status' => 'accepted', 'mensaje' => 'Anulación revertida ante el SIAT', 'raw' => $response];
            }

            $this->registrarTransaccion('reversionAnulacionFactura', $params, $response, SiatTransaccion::ESTADO_RECHAZO, $facturaId);
            return ['status' => 'rejected', 'mensaje' => $this->extractSiatMessage($r), 'raw' => $response];
        } catch (SoapFault $fault) {
            Log::error('SIAT reversionAnulacionFactura: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'reversionAnulacionFactura',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO,
                $facturaId
            );
            return [
                'status'  => $offline ? 'offline' : 'rejected',
                'mensaje' => $fault->getMessage(),
                'raw'     => null,
            ];
        }
    }

    /**
     * Consulta ante el SIAT el estado oficial de una factura ya emitida.
     * status: 'valida' | 'anulada' | 'no_existe' | 'error'
     */
    public function verificarEstadoFactura(
        string $cuis,
        string $cufd,
        string $cuf,
        ?int $facturaId = null,
        int $codigoDocumentoSector = 1,
        int $codigoEmision = 1,
        int $tipoFacturaDocumento = 1,
    ): array {
        $params = ['SolicitudServicioVerificacionEstadoFactura' => array_merge($this->getBaseParameters(), [
            'codigoDocumentoSector' => $codigoDocumentoSector,
            'codigoEmision'         => $codigoEmision,
            'tipoFacturaDocumento'  => $tipoFacturaDocumento,
            'cuis'                  => $cuis,
            'cufd'                  => $cufd,
            'cuf'                   => $cuf,
        ])];

        try {
            $client   = $this->getSoapClient($this->resolverServicioFacturacion($codigoDocumentoSector));
            $response = $client->verificacionEstadoFactura($params);
            $r = $response->RespuestaEstadoFactura ?? $response->RespuestaServicioFacturacion ?? null;

            if (!$r) {
                $this->registrarTransaccion('verificacionEstadoFactura', $params, $response, SiatTransaccion::ESTADO_RECHAZO, $facturaId);
                return ['success' => false, 'status' => 'error', 'mensaje' => 'Sin respuesta del SIAT', 'raw' => $response];
            }

            $this->registrarTransaccion('verificacionEstadoFactura', $params, $response, SiatTransaccion::ESTADO_EXITO, $facturaId);

            $codigoEstado = isset($r->codigoEstado) ? (int) $r->codigoEstado : null;
            $descripcion  = $this->normalizarTextoEstado($r->codigoDescripcion ?? $r->estadoFactura ?? '');

            $status = match (true) {
                $codigoEstado === 691 || str_contains($descripcion, 'ANULA')                             => 'anulada',
                $codigoEstado === 692 || str_contains($descripcion, 'EXISTE')                            => 'no_existe',
                str_contains($descripcion, 'INVALID') || str_contains($descripcion, 'NO VALID')          => 'error',
                $codigoEstado === 690 || str_contains($descripcion, 'VALID')                             => 'valida',
                default                                                                                  => 'error',
            };

            return [
                'success'     => true,
                'status'      => $status,
                'descripcion' => $r->codigoDescripcion ?? $r->estadoFactura ?? null,
                'raw'         => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT verificarEstadoFactura: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'verificacionEstadoFactura',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO,
                $facturaId
            );
            return [
                'success' => false,
                'status'  => 'error',
                'mensaje' => $fault->getMessage(),
                'offline' => $offline,
            ];
        }
    }

    // ==========================================
    // CONTINGENCIA (EVENTOS SIGNIFICATIVOS Y PAQUETES OFFLINE)
    // ==========================================

    public function registrarEventoSignificativo(
        string $cuis,
        string $cufdAuth,
        int $codigoMotivo,
        string $descripcion,
        CarbonInterface $inicio,
        CarbonInterface $fin,
        string $cufdEvento
    ): array {
        $params = ['SolicitudEventoSignificativo' => array_merge($this->getBaseParameters(false), [
            'codigoMotivoEvento'     => $codigoMotivo,
            'cufd'                   => $cufdAuth,
            'cufdEvento'             => $cufdEvento,
            'cuis'                   => $cuis,
            'descripcion'            => $descripcion,
            'fechaHoraInicioEvento'  => $inicio->format('Y-m-d\TH:i:s.v'),
            'fechaHoraFinEvento'     => $fin->format('Y-m-d\TH:i:s.v'),
        ])];

        try {
            $client   = $this->getSoapClient('FacturacionOperaciones');
            $response = $client->registroEventoSignificativo($params);
            $r = $response->RespuestaListaEventos ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('registroEventoSignificativo', $params, $response, SiatTransaccion::ESTADO_EXITO);
                return [
                    'success'         => true,
                    'codigoRecepcion' => $r->codigoRecepcionEventoSignificativo ?? null,
                ];
            }

            $this->registrarTransaccion('registroEventoSignificativo', $params, $response, SiatTransaccion::ESTADO_RECHAZO);
            return ['success' => false, 'mensaje' => $this->extractSiatMessage($r)];
        } catch (SoapFault $fault) {
            Log::error('SIAT registrarEventoSignificativo: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'registroEventoSignificativo',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return [
                'success' => false,
                'offline' => $offline,
                'mensaje' => $fault->getMessage(),
            ];
        }
    }

    public function enviarPaqueteOffline(
        string $cuis,
        string $cufd,
        string $archivoBinario,
        string $issueDate,
        string $hashArchivo,
        int $cantidadFacturas,
        string $codigoEvento,
        ?string $cafc = null,
        int $codigoDocumentoSector = 1,
        int $codigoEmision = 2,
        int $tipoFacturaDocumento = 1,
    ): array {
        $body = array_merge($this->getBaseParameters(), [
            'codigoDocumentoSector' => $codigoDocumentoSector,
            'codigoEmision'         => $codigoEmision,
            'tipoFacturaDocumento'  => $tipoFacturaDocumento,
            'cuis'                  => $cuis,
            'cufd'                  => $cufd,
            'archivo'               => $archivoBinario,
            'fechaEnvio'            => $issueDate,
            'hashArchivo'           => $hashArchivo,
            'cantidadFacturas'      => $cantidadFacturas,
            'codigoEvento'          => $codigoEvento,
        ]);

        if ($cafc !== null) {
            $body['cafc'] = $cafc;
        }

        $params = ['SolicitudServicioRecepcionPaquete' => $body];

        try {
            $client   = $this->getSoapClient($this->resolverServicioFacturacion($codigoDocumentoSector));
            $response = $client->recepcionPaqueteFactura($params);
            $r = $response->RespuestaServicioFacturacion ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('recepcionPaqueteFactura', $params, $response, SiatTransaccion::ESTADO_EXITO);
                return [
                    'status'          => 'received',
                    'codigoRecepcion' => $r->codigoRecepcion ?? null,
                    'mensaje'         => 'Paquete recibido por el SIAT, pendiente de validación',
                    'raw'             => $response,
                ];
            }

            $this->registrarTransaccion('recepcionPaqueteFactura', $params, $response, SiatTransaccion::ESTADO_RECHAZO);
            return [
                'status'          => 'rejected',
                'codigoRecepcion' => null,
                'mensaje'         => $this->extractSiatMessage($r),
                'raw'             => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT enviarPaqueteOffline: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'recepcionPaqueteFactura',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return [
                'status'          => $offline ? 'offline' : 'rejected',
                'codigoRecepcion' => null,
                'mensaje'         => $fault->getMessage(),
                'raw'             => null,
            ];
        }
    }

    /**
     * Consulta el resultado de validación de un paquete ya enviado.
     * status: 'accepted' | 'observed' | 'rejected' | 'processing' | 'offline'
     */
    public function validarPaqueteOffline(
        string $cuis,
        string $cufd,
        string $codigoRecepcionPaquete,
        int $codigoDocumentoSector = 1,
        int $codigoEmision = 2,
        int $tipoFacturaDocumento = 1,
    ): array {
        $params = ['SolicitudServicioValidacionRecepcionPaquete' => array_merge($this->getBaseParameters(), [
            'codigoDocumentoSector' => $codigoDocumentoSector,
            'codigoEmision'         => $codigoEmision,
            'tipoFacturaDocumento'  => $tipoFacturaDocumento,
            'cuis'                  => $cuis,
            'cufd'                  => $cufd,
            'codigoRecepcion'       => $codigoRecepcionPaquete,
        ])];

        try {
            $client   = $this->getSoapClient($this->resolverServicioFacturacion($codigoDocumentoSector));
            $response = $client->validacionRecepcionPaqueteFactura($params);
            $r = $response->RespuestaServicioFacturacion ?? null;

            $codigoEstado      = isset($r->codigoEstado) ? (int) $r->codigoEstado : null;
            $codigoDescripcion = $this->normalizarTextoEstado($r->codigoDescripcion ?? '');

            $status = match (true) {
                $codigoEstado === 908 || $codigoDescripcion === 'VALIDADA'                                => 'accepted',
                $codigoEstado === 904 || $codigoDescripcion === 'OBSERVADA'                               => 'observed',
                $codigoEstado === 901 || in_array($codigoDescripcion, ['EN PROCESO', 'PENDIENTE'], true)  => 'processing',
                $codigoEstado === 902 || $codigoDescripcion === 'RECHAZADA'                               => 'rejected',
                default                                                                                   => 'rejected',
            };

            $this->registrarTransaccion(
                'validacionRecepcionPaqueteFactura',
                $params,
                $response,
                in_array($status, ['accepted', 'processing'], true)
                    ? SiatTransaccion::ESTADO_EXITO
                    : SiatTransaccion::ESTADO_RECHAZO
            );

            return [
                'status'   => $status,
                'mensaje'  => $this->extractSiatMessage($r),
                'mensajes' => $this->normalizarMensajesRecepcion($r),
                'raw'      => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT validarPaqueteOffline: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'validacionRecepcionPaqueteFactura',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return [
                'status'   => $offline ? 'offline' : 'rejected',
                'mensaje'  => $fault->getMessage(),
                'mensajes' => [],
                'raw'      => null,
            ];
        }
    }

    // ==========================================
    // SINCRONIZACIÓN DE CATÁLOGOS PARAMÉTRICOS
    // ==========================================

    private function sincronizar(string $operacion, string $nodoRespuesta, string $campoLista): array
    {
        $cuis = $this->getActiveCuis();
        if (!$cuis) {
            return ['success' => false, 'mensaje' => 'Sin CUIS para sincronizar.'];
        }

        $params = ['SolicitudSincronizacion' => array_merge($this->getBaseParameters(false), ['cuis' => $cuis])];

        try {
            $client   = $this->getSoapClient('FacturacionSincronizacion');
            $response = $client->$operacion($params);
            $r = $response->$nodoRespuesta ?? null;

            if (!$r || empty($r->transaccion)) {
                $this->registrarTransaccion($operacion, $params, $response, SiatTransaccion::ESTADO_RECHAZO);
                return ['success' => false, 'mensaje' => $this->extractSiatMessage($r)];
            }

            $this->registrarTransaccion($operacion, $params, $response, SiatTransaccion::ESTADO_EXITO);

            $items = $r->$campoLista ?? [];
            if (is_object($items)) {
                $items = [$items];
            } elseif (!is_array($items)) {
                $items = [];
            }

            return ['success' => true, 'items' => $items];
        } catch (SoapFault $fault) {
            Log::error("SIAT {$operacion}: " . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                $operacion,
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return ['success' => false, 'offline' => $offline, 'mensaje' => $fault->getMessage()];
        }
    }

    public function sincronizarActividades(): array
    {
        return $this->sincronizar('sincronizarActividades', 'RespuestaListaActividades', 'listaActividades');
    }

    public function sincronizarProductosServicios(): array
    {
        return $this->sincronizar('sincronizarListaProductosServicios', 'RespuestaListaProductos', 'listaCodigos');
    }

    public function sincronizarUnidadesMedida(): array
    {
        return $this->sincronizar('sincronizarParametricaUnidadMedida', 'RespuestaListaParametricas', 'listaCodigos');
    }

    public function sincronizarLeyendas(): array
    {
        return $this->sincronizar('sincronizarListaLeyendasFactura', 'RespuestaListaParametricasLeyendas', 'listaLeyendas');
    }

    public function sincronizarTiposDocumentoIdentidad(): array
    {
        return $this->sincronizar('sincronizarParametricaTipoDocumentoIdentidad', 'RespuestaListaParametricas', 'listaCodigos');
    }

    public function sincronizarMetodosPago(): array
    {
        return $this->sincronizar('sincronizarParametricaTipoMetodoPago', 'RespuestaListaParametricas', 'listaCodigos');
    }

    public function sincronizarMotivosAnulacion(): array
    {
        return $this->sincronizar('sincronizarParametricaMotivoAnulacion', 'RespuestaListaParametricas', 'listaCodigos');
    }

    public function sincronizarTiposMoneda(): array
    {
        return $this->sincronizar('sincronizarParametricaTipoMoneda', 'RespuestaListaParametricas', 'listaCodigos');
    }

    public function sincronizarTiposDocumentoSector(): array
    {
        return $this->sincronizar('sincronizarParametricaTipoDocumentoSector', 'RespuestaListaParametricas', 'listaCodigos');
    }

    public function sincronizarMotivosEventoSignificativo(): array
    {
        return $this->sincronizar('sincronizarParametricaEventosSignificativos', 'RespuestaListaParametricas', 'listaCodigos');
    }

    /**
     * Deriva de reloj: compara la hora oficial del SIN contra la hora local.
     *
     * @return array{success: bool, fechaHora?: string, deriva_segundos?: int, mensaje?: string}
     */
    public function sincronizarFechaHora(): array
    {
        $cuis = $this->getActiveCuis();
        if (!$cuis) {
            return ['success' => false, 'mensaje' => 'Sin CUIS para consultar la hora del SIN.'];
        }

        $params = ['SolicitudSincronizacion' => array_merge($this->getBaseParameters(false), ['cuis' => $cuis])];

        try {
            $client   = $this->getSoapClient('FacturacionSincronizacion');
            $response = $client->sincronizarFechaHora($params);
            $r = $response->RespuestaFechaHora ?? null;

            if (!$r || empty($r->transaccion) || empty($r->fechaHora)) {
                $this->registrarTransaccion('sincronizarFechaHora', $params, $response, SiatTransaccion::ESTADO_RECHAZO);
                return ['success' => false, 'mensaje' => $this->extractSiatMessage($r)];
            }

            $this->registrarTransaccion('sincronizarFechaHora', $params, $response, SiatTransaccion::ESTADO_EXITO);

            $horaSin   = Carbon::parse($r->fechaHora);
            $derivaSeg = (int) round(Carbon::now()->diffInSeconds($horaSin, false));

            return ['success' => true, 'fechaHora' => $r->fechaHora, 'deriva_segundos' => $derivaSeg];
        } catch (SoapFault $fault) {
            Log::error('SIAT sincronizarFechaHora: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'sincronizarFechaHora',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );
            return ['success' => false, 'offline' => $offline, 'mensaje' => $fault->getMessage()];
        }
    }

    /**
     * Extrae un mensaje legible de la respuesta del SIAT.
     */
    private function extractSiatMessage($response): string
    {
        if (!$response) {
            return 'Sin respuesta del SIAT';
        }
        if (isset($response->mensajesList)) {
            $msg = $response->mensajesList;
            if (is_array($msg)) {
                $texto = collect($msg)
                    ->map(fn ($m) => trim((string) ($m->descripcion ?? '')))
                    ->filter()
                    ->implode(' | ');
                if ($texto !== '') {
                    return $texto;
                }
            } elseif (!empty($msg->descripcion)) {
                return (string) $msg->descripcion;
            } else {
                return json_encode($msg, JSON_UNESCAPED_UNICODE) ?: 'Respuesta sin mensaje';
            }
        }
        return $response->codigoDescripcion ?? 'Respuesta sin mensaje';
    }

    /**
     * Normaliza mensajesList a un array plano de arrays.
     *
     * @return array<int, array{codigo: ?int, descripcion: ?string, advertencia: bool, numeroArchivo: ?int, numeroDetalle: ?int}>
     */
    private function normalizarMensajesRecepcion($response): array
    {
        if (!$response || empty($response->mensajesList)) {
            return [];
        }

        $mensajes = $response->mensajesList;
        if (is_object($mensajes)) {
            $mensajes = [$mensajes];
        }

        return collect($mensajes)->map(fn ($m) => [
            'codigo'        => isset($m->codigo) ? (int) $m->codigo : null,
            'descripcion'   => $m->descripcion ?? null,
            'advertencia'   => (bool) ($m->advertencia ?? false),
            'numeroArchivo' => isset($m->numeroArchivo) ? (int) $m->numeroArchivo : null,
            'numeroDetalle' => isset($m->numeroDetalle) ? (int) $m->numeroDetalle : null,
        ])->all();
    }

    private function contieneCodigoMensaje($response, int $codigoBuscado): bool
    {
        foreach ($this->normalizarMensajesRecepcion($response) as $mensaje) {
            if ($mensaje['codigo'] === $codigoBuscado) {
                return true;
            }
        }

        return false;
    }

    private function normalizarTextoEstado(string $texto): string
    {
        $upper = trim(mb_strtoupper($texto, 'UTF-8'));

        return strtr($upper, [
            'Á' => 'A',
            'É' => 'E',
            'Í' => 'I',
            'Ó' => 'O',
            'Ú' => 'U',
        ]);
    }

    protected function resolverServicioFacturacion(int $codigoDocumentoSector): string
    {
        $servicios = config('siat.servicios_por_sector', []);
        if (isset($servicios[$codigoDocumentoSector])) {
            return $servicios[$codigoDocumentoSector];
        }

        $modalidad = (int) ($this->getBaseParameters()['codigoModalidad'] ?? 2);

        return $modalidad === 1
            ? 'ServicioFacturacionElectronica'
            : 'ServicioFacturacionComputarizada';
    }


    // ==========================================
    // VERIFICACIÓN DE NIT Y PUNTOS DE VENTA
    // ==========================================

    /**
     * Verifica si un NIT es válido ante el SIN (FacturacionCodigos::verificarNit).
     * Código 986 = NIT ACTIVO | Código 994 = NIT INEXISTENTE.
     */
    public function verificarNit(string $cuis, string $nitParaVerificacion): array
    {
        $base = $this->getBaseParameters();
        unset($base['codigoPuntoVenta']);

        $params = ['SolicitudVerificarNit' => array_merge($base, [
            'cuis'                => $cuis,
            'nitParaVerificacion' => $nitParaVerificacion,
        ])];

        try {
            $client   = $this->getSoapClient('FacturacionCodigos');
            $response = $client->verificarNit($params);
            $r        = $response->RespuestaVerificarNit ?? null;

            $transaccion = (bool) ($r->transaccion ?? false);
            $mensajes    = $this->normalizarMensajesRecepcion($r);
            $codigo      = $mensajes[0]['codigo'] ?? null;
            $descripcion = $mensajes[0]['descripcion'] ?? ($transaccion ? 'NIT ACTIVO' : 'NIT NO VALIDO');

            $this->registrarTransaccion(
                'verificarNit',
                $params,
                $response,
                $transaccion ? SiatTransaccion::ESTADO_EXITO : SiatTransaccion::ESTADO_RECHAZO
            );

            return [
                'success'  => true,
                'valido'   => $transaccion,
                'codigo'   => $codigo,
                'mensaje'  => $descripcion,
                'mensajes' => $mensajes,
                'raw'      => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT verificarNit: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'verificarNit',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );

            return [
                'success' => false,
                'valido'  => false,
                'offline' => $offline,
                'mensaje' => $fault->getMessage(),
            ];
        }
    }

    /**
     * Registra un nuevo Punto de Venta ante el SIN (FacturacionOperaciones::registroPuntoVenta).
     */
    public function registroPuntoVenta(
        string $cuis,
        int $codigoTipoPuntoVenta,
        string $nombrePuntoVenta,
        string $descripcion
    ): array {
        $base = $this->getBaseParameters();
        unset($base['codigoPuntoVenta']);

        $params = ['SolicitudRegistroPuntoVenta' => array_merge($base, [
            'cuis'                 => $cuis,
            'codigoTipoPuntoVenta' => $codigoTipoPuntoVenta,
            'nombrePuntoVenta'     => $nombrePuntoVenta,
            'descripcion'          => $descripcion,
        ])];

        try {
            $client   = $this->getSoapClient('FacturacionOperaciones');
            $response = $client->registroPuntoVenta($params);
            $r        = $response->RespuestaRegistroPuntoVenta ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('registroPuntoVenta', $params, $response, SiatTransaccion::ESTADO_EXITO);

                return [
                    'success'            => true,
                    'codigo_punto_venta' => (int) ($r->codigoPuntoVenta ?? 0),
                    'mensaje'            => 'Punto de venta registrado correctamente ante el SIN.',
                    'raw'                => $response,
                ];
            }

            $this->registrarTransaccion('registroPuntoVenta', $params, $response, SiatTransaccion::ESTADO_RECHAZO);

            return [
                'success' => false,
                'mensaje' => $this->extractSiatMessage($r),
                'raw'     => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT registroPuntoVenta: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'registroPuntoVenta',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );

            return ['success' => false, 'offline' => $offline, 'mensaje' => $fault->getMessage()];
        }
    }

    /**
     * Consulta los Puntos de Venta activos de una sucursal (FacturacionOperaciones::consultaPuntoVenta).
     */
    public function consultaPuntoVenta(string $cuis): array
    {
        $base = $this->getBaseParameters(false);
        unset($base['codigoPuntoVenta']);

        $params = ['SolicitudConsultaPuntoVenta' => array_merge($base, [
            'cuis' => $cuis,
        ])];

        try {
            $client   = $this->getSoapClient('FacturacionOperaciones');
            $response = $client->consultaPuntoVenta($params);
            $r        = $response->RespuestaConsultaPuntoVenta ?? null;

            if ($r && !empty($r->transaccion)) {
                $lista = $r->listaPuntosVentas ?? [];
                if (is_object($lista)) {
                    $lista = [$lista];
                }

                $puntos = collect($lista)->map(fn ($pv) => [
                    'codigo' => (int) ($pv->codigoPuntoVenta ?? 0),
                    'nombre' => $pv->nombrePuntoVenta ?? null,
                    'tipo'   => $pv->tipoPuntoVenta ?? null,
                ])->values()->all();

                $this->registrarTransaccion('consultaPuntoVenta', $params, $response, SiatTransaccion::ESTADO_EXITO);

                return [
                    'success'      => true,
                    'puntos_venta' => $puntos,
                    'raw'          => $response,
                ];
            }

            $this->registrarTransaccion('consultaPuntoVenta', $params, $response, SiatTransaccion::ESTADO_RECHAZO);

            return [
                'success' => false,
                'mensaje' => $this->extractSiatMessage($r),
                'raw'     => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT consultaPuntoVenta: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'consultaPuntoVenta',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );

            return ['success' => false, 'offline' => $offline, 'mensaje' => $fault->getMessage()];
        }
    }

    /**
     * Cierra un Punto de Venta ante el SIN (FacturacionOperaciones::cierrePuntoVenta).
     */
    public function cierrePuntoVenta(string $cuis, int $codigoPuntoVenta): array
    {
        $base = $this->getBaseParameters(false);

        $params = ['SolicitudCierrePuntoVenta' => array_merge($base, [
            'cuis'             => $cuis,
            'codigoPuntoVenta' => $codigoPuntoVenta,
        ])];

        try {
            $client   = $this->getSoapClient('FacturacionOperaciones');
            $response = $client->cierrePuntoVenta($params);
            $r        = $response->RespuestaCierrePuntoVenta ?? null;

            if ($r && !empty($r->transaccion)) {
                $this->registrarTransaccion('cierrePuntoVenta', $params, $response, SiatTransaccion::ESTADO_EXITO);

                return [
                    'success'            => true,
                    'codigo_punto_venta' => (int) ($r->codigoPuntoVenta ?? $codigoPuntoVenta),
                    'mensaje'            => 'Punto de venta cerrado correctamente ante el SIN.',
                    'raw'                => $response,
                ];
            }

            $this->registrarTransaccion('cierrePuntoVenta', $params, $response, SiatTransaccion::ESTADO_RECHAZO);

            return [
                'success' => false,
                'mensaje' => $this->extractSiatMessage($r),
                'raw'     => $response,
            ];
        } catch (SoapFault $fault) {
            Log::error('SIAT cierrePuntoVenta: ' . $fault->getMessage());
            $offline = $this->isNetworkFailure($fault);
            $this->registrarTransaccion(
                'cierrePuntoVenta',
                $params,
                $fault->getMessage(),
                $offline ? SiatTransaccion::ESTADO_OFFLINE : SiatTransaccion::ESTADO_RECHAZO
            );

            return ['success' => false, 'offline' => $offline, 'mensaje' => $fault->getMessage()];
        }
    }
}