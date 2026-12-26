<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Laboratorio de Pruebas SIAT — ApiFacGM</title>
    @vite(['resources/css/test-factura.css', 'resources/js/test-factura.js'])
</head>

<body>
    <header class="topbar">
        <div>
            <h1>ApiFacGM — Laboratorio de Emisión y Contingencias SIAT</h1>
            <p>Emisión individual, envío masivo, simulador de corte de red, contingencias y anulaciones</p>
        </div>
        <div class="topbar-right">
            <span id="pillConexion" class="status-pill status-online">&#9679; SIAT EN LÍNEA</span>
            <a href="{{ url('/panel') }}" class="btn-back">&larr; Volver al Panel</a>
        </div>
    </header>

    <main class="layout">
        <!-- COLUMNA IZQUIERDA: EMISIÓN INDIVIDUAL Y RESPUESTA -->
        <div>
            <div class="card">
                <div class="card-title">
                    <h2>Emisión de Factura · POST /api/facturas</h2>
                    <span id="tiempoRespuesta">Listo para emitir</span>
                </div>

                <div class="field">
                    <label for="apiKey">API Key del Sistema Cliente (Authorization: Bearer)</label>
                    <input type="text" id="apiKey" placeholder="Pega aquí tu API Key">
                    <div class="help">Se guarda automáticamente en tu navegador para todas las pruebas.</div>
                </div>

                <div class="field">
                    <label for="jsonBody">Cuerpo de la solicitud (JSON)</label>
                    <textarea id="jsonBody" rows="18"></textarea>
                </div>

                <div class="btn-group">
                    <button type="button" class="btn btn-emerald" id="btnEnviar">Enviar Factura</button>
                    <button type="button" class="btn btn-outline" id="btnNuevaRef">Nueva referencia_externa</button>
                    <button type="button" class="btn btn-outline" id="btnAgregarProd">+ Agregar Producto</button>
                </div>
            </div>

            <div class="card">
                <div class="card-title">
                    <h2>Respuesta de la API</h2>
                    <div class="btn-group btn-group-no-margin">
                        <a id="linkGrafica" href="#" target="_blank" class="btn btn-blue btn-sm is-hidden">Ver Factura (PDF/QR)</a>
                        <a id="linkQrSiat" href="#" target="_blank" class="btn btn-outline btn-sm is-hidden">Consulta QR en SIAT</a>
                    </div>
                </div>

                <div id="resumenFactura" class="summary-grid is-hidden">
                    <div class="summary-box"><small>ID / Número</small><strong id="resNum">-</strong></div>
                    <div class="summary-box"><small>Estado</small><strong id="resEstado">-</strong></div>
                    <div class="summary-box"><small>Emisión</small><strong id="resEmision">-</strong></div>
                    <div class="summary-box"><small>CUF</small><strong id="resCuf">-</strong></div>
                </div>

                <pre id="rawResponse" class="console">Aún no se ha ejecutado ninguna petición.</pre>
            </div>
        </div>

        <!-- COLUMNA DERECHA: CONTROLES DE SIMULACIÓN Y OPERACIÓN -->
        <aside>
            <!-- 1. CONEXIÓN DE INTERNET / SIAT -->
            <div class="card">
                <div class="card-title">
                    <h2>1 · Simulador de Conexión SIAT</h2>
                    <span id="txtEstadoRed">Verificando...</span>
                </div>
                <p class="help help-intro">
                    Corta la comunicación hacia Impuestos para forzar emisión <strong>Offline (código 2)</strong> sin editar el <code>.env</code> ni reiniciar el servidor.
                </p>
                <div class="btn-group">
                    <button type="button" id="btnCortarRed" class="btn btn-danger btn-full">
                        Cortar Conexión SIAT
                    </button>
                    <button type="button" id="btnActivarRed" class="btn btn-emerald btn-full">
                        Reactivar Conexión SIAT
                    </button>
                </div>
            </div>

            <!-- 2. ANULACIÓN / REVERSIÓN (1 O VARIAS FACTURAS) -->
            <div class="card">
                <div class="card-title">
                    <h2>2 · Anulación y Reversión de Facturas</h2>
                    <span>Individual o múltiple</span>
                </div>

                <div class="row-2">
                    <div class="field">
                        <label for="idsAnular">ID(s) de Factura</label>
                        <input type="text" id="idsAnular" placeholder="Ej. 9  ó  7, 8, 9">
                        <div class="help">Separa con comas para anular o revertir varias.</div>
                    </div>
                    <div class="field">
                        <label for="motivoAnulacion">Motivo de Anulación (SIN)</label>
                        <select id="motivoAnulacion">
                            <option value="1">1 · Factura mal emitida</option>
                            <option value="2">2 · Nota crédito-débito mal emitida</option>
                            <option value="3">3 · Datos de emisión incorrectos</option>
                            <option value="4">4 · Factura o nota devuelta</option>
                        </select>
                    </div>
                </div>

                <div class="btn-group">
                    <button type="button" id="btnAnular" class="btn btn-danger">Anular</button>
                    <button type="button" id="btnRevertir" class="btn btn-amber">Revertir Anulación</button>
                    <button type="button" id="btnVerEstado" class="btn btn-blue">Ver Estado SIN</button>
                </div>
            </div>

            <!-- 3. TIPOS DE CONTINGENCIA Y RECONCILIACIÓN -->
            <div class="card">
                <div class="card-title">
                    <h2>3 · Tipos de Contingencia SIAT</h2>
                    <span id="badgeTipoCont" class="badge-tipo badge-offline">OFFLINE</span>
                </div>

                <div class="field">
                    <label for="motivoContingencia">Tipo / Motivo de Evento Significativo</label>
                    <select id="motivoContingencia">
                        <option value="1" data-modo="offline">1 · Corte del servicio de Internet</option>
                        <option value="2" data-modo="offline">2 · Inaccesibilidad al Servicio Web del SIN</option>
                        <option value="3" data-modo="offline">3 · Ingreso a zonas sin Internet (vehículos)</option>
                        <option value="4" data-modo="offline">4 · Venta en lugares sin Internet</option>
                        <option value="5" data-modo="cafc">5 · Virus informático o falla de software (CAFC)</option>
                        <option value="6" data-modo="cafc">6 · Cambio de infraestructura o falla hardware (CAFC)</option>
                        <option value="7" data-modo="cafc">7 · Corte de suministro de energía eléctrica (CAFC)</option>
                    </select>
                    <div id="helpContingencia" class="help">
                        Motivos 1 al 4: emisión offline automática. Al volver la red, presiona Reconciliar para empaquetar y validar ante el SIN.
                    </div>
                </div>

                <div class="field">
                    <label for="descContingencia">Descripción del Evento</label>
                    <input type="text" id="descContingencia" value="Corte del servicio de Internet en sucursal">
                </div>

                <div class="btn-group">
                    <button type="button" id="btnAbrirEvento" class="btn btn-amber">Abrir Evento</button>
                    <button type="button" id="btnProcesarCont" class="btn btn-emerald">Reconciliar y Validar Pendientes</button>
                </div>
            </div>

            <!-- 4. ENVÍO MASIVO -->
            <div class="card">
                <div class="card-title">
                    <h2>4 · Modo de Envío Masivo</h2>
                    <span>Pruebas de volumen / contingencia</span>
                </div>

                <div class="row-2">
                    <div class="field">
                        <label for="cantidadMasiva">Cantidad de Facturas</label>
                        <input type="number" id="cantidadMasiva" value="3" min="1" max="50">
                    </div>
                    <div class="field">
                        <label for="modoMasivo">Método de Envío</label>
                        <select id="modoMasivo">
                            <option value="rafaga">Ráfaga individual (POST /api/facturas x N)</option>
                            <option value="lote">Paquete por lote (POST /api/facturas/lote)</option>
                        </select>
                    </div>
                </div>

                <div class="btn-group">
                    <button type="button" id="btnMasivo" class="btn btn-slate btn-full">
                        Ejecutar Envío Masivo
                    </button>
                </div>
            </div>

            <!-- BITÁCORA DE OPERACIONES DEL PANEL DERECHO -->
            <div class="card">
                <div class="card-title">
                    <h2>Bitácora de Acciones</h2>
                    <button type="button" id="btnLimpiarLog" class="btn btn-outline btn-xs">Limpiar</button>
                </div>
                <div id="logPanel" class="log-list">
                    <div class="log-item">Esperando acciones...</div>
                </div>
            </div>
        </aside>
    </main>
</body>

</html>