const STORAGE_KEY = 'apifacgm_test_apikey';
let contadorProductos = 1;

const PAYLOAD_BASE = {
    emisor_nit: '3327479013',
    codigo_documento_sector: 1,
    tipo_factura_documento: 1,
    metodo_pago: 1,
    referencia_externa: 'orden_' + Date.now(),
    cliente: {
        nombre_razon_social: 'Cliente de Prueba',
        tipo_documento: 1,
        numero_documento: '44864646',
    },
    detalle: [
        {
            actividad_economica: '620000',
            codigo_producto_sin: '83131',
            codigo_producto: 'P001',
            descripcion: 'Servicio de consultoria TI',
            cantidad: 1,
            unidad_medida: 58,
            precio_unitario: 100,
        },
    ],
};

function headersApi() {
    const key = document.getElementById('apiKey').value.trim();
    localStorage.setItem(STORAGE_KEY, key);

    return {
        Authorization: 'Bearer ' + key,
        Accept: 'application/json',
        'Content-Type': 'application/json',
    };
}

function addLog(mensaje, tipo = '') {
    const box = document.getElementById('logPanel');
    if (box.children.length === 1 && box.children[0].textContent === 'Esperando acciones...') {
        box.innerHTML = '';
    }

    const hora = new Date().toLocaleTimeString();
    const div = document.createElement('div');
    div.className = 'log-item' + (tipo ? ' log-' + tipo : '');
    div.textContent = `[${hora}] ${mensaje}`;
    box.prepend(div);
}

function limpiarLog() {
    document.getElementById('logPanel').innerHTML = '<div class="log-item">Esperando acciones...</div>';
}

function agregarIdALista(id) {
    if (!id) return;
    const input = document.getElementById('idsAnular');
    const actuales = input.value
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);

    if (!actuales.includes(String(id))) {
        actuales.push(String(id));
        input.value = actuales.join(', ');
    }
}

function nuevaReferencia() {
    try {
        const obj = JSON.parse(document.getElementById('jsonBody').value);
        obj.referencia_externa = 'orden_' + Date.now() + '_' + Math.floor(Math.random() * 100);
        document.getElementById('jsonBody').value = JSON.stringify(obj, null, 2);
    } catch {
        alert('El JSON actual no es válido.');
    }
}

function agregarProductoDemo() {
    try {
        const obj = JSON.parse(document.getElementById('jsonBody').value);
        if (!Array.isArray(obj.detalle)) obj.detalle = [];

        contadorProductos++;
        obj.detalle.push({
            actividad_economica: '620000',
            codigo_producto_sin: '83131',
            codigo_producto: 'P00' + contadorProductos,
            descripcion: 'Servicio adicional #' + contadorProductos,
            cantidad: 1,
            unidad_medida: 58,
            precio_unitario: 50 * contadorProductos,
        });

        document.getElementById('jsonBody').value = JSON.stringify(obj, null, 2);
    } catch {
        alert('El JSON actual no es válido.');
    }
}

function pintarRespuesta(status, ms, data) {
    document.getElementById('tiempoRespuesta').textContent = `HTTP ${status} · ${(ms / 1000).toFixed(2)}s`;
    document.getElementById('rawResponse').textContent = JSON.stringify(data, null, 2);

    const fac = data?.factura;
    const resumen = document.getElementById('resumenFactura');
    const linkQr = document.getElementById('linkQrSiat');
    const linkGraf = document.getElementById('linkGrafica');

    if (fac) {
        resumen.classList.remove('is-hidden');
        document.getElementById('resNum').textContent = `ID ${fac.id} / #${fac.numero}`;
        document.getElementById('resEstado').textContent = `${fac.siat_estado} (${fac.estado})`;
        document.getElementById('resEmision').textContent = fac.codigo_emision == 2 ? '2 · Offline' : '1 · Online';
        document.getElementById('resCuf').textContent = fac.cuf || '-';

        agregarIdALista(fac.id);

        if (fac.cuf) {
            linkGraf.href = `/factura/${fac.cuf}`;
            linkGraf.classList.remove('is-hidden');
        } else {
            linkGraf.classList.add('is-hidden');
        }

        if (data?.representacion_grafica?.qr_url) {
            linkQr.href = data.representacion_grafica.qr_url;
            linkQr.classList.remove('is-hidden');
        } else {
            linkQr.classList.add('is-hidden');
        }
    } else {
        resumen.classList.add('is-hidden');
        linkGraf.classList.add('is-hidden');
        linkQr.classList.add('is-hidden');
    }
}

async function enviarFactura() {
    const btn = document.getElementById('btnEnviar');
    btn.disabled = true;
    const inicio = performance.now();

    try {
        const body = document.getElementById('jsonBody').value;
        JSON.parse(body);

        const resp = await fetch('/api/facturas', {
            method: 'POST',
            headers: headersApi(),
            body,
        });
        const data = await resp.json();
        pintarRespuesta(resp.status, performance.now() - inicio, data);

        if (resp.ok && data.factura) {
            addLog(
                `Emitida factura #${data.factura.numero} (ID ${data.factura.id}) -> ${data.factura.siat_estado}`,
                data.factura.siat_estado === 'offline' ? 'warn' : 'ok'
            );
        } else {
            addLog(`Error emisión (HTTP ${resp.status}): ${data.error || data.message || 'Revisar respuesta'}`, 'err');
        }
    } catch (e) {
        addLog('Error al enviar factura: ' + e.message, 'err');
    } finally {
        btn.disabled = false;
    }
}

// 1. CONEXIÓN SIAT
function pintarEstadoRed(offline) {
    const pill = document.getElementById('pillConexion');
    const txt = document.getElementById('txtEstadoRed');
    document.getElementById('btnCortarRed').disabled = offline;
    document.getElementById('btnActivarRed').disabled = !offline;

    if (offline) {
        pill.className = 'status-pill status-offline';
        pill.innerHTML = '&#9679; SIAT DESCONECTADO (OFFLINE)';
        txt.textContent = 'Corte simulado activo';
    } else {
        pill.className = 'status-pill status-online';
        pill.innerHTML = '&#9679; SIAT EN LÍNEA';
        txt.textContent = 'Conectado a Piloto/Prod';
    }
}

async function consultarConexion() {
    try {
        const resp = await fetch('/api/dev/siat-conexion', { headers: { Accept: 'application/json' } });
        if (!resp.ok) return;
        const data = await resp.json();
        pintarEstadoRed(Boolean(data.offline));
    } catch {
        document.getElementById('txtEstadoRed').textContent = 'Endpoint dev no configurado';
    }
}

async function cambiarConexion(offline) {
    try {
        const resp = await fetch('/api/dev/siat-conexion', {
            method: 'POST',
            headers: headersApi(),
            body: JSON.stringify({ offline }),
        });
        const data = await resp.json();
        if (resp.ok) {
            pintarEstadoRed(Boolean(data.offline));
            addLog(data.mensaje, offline ? 'warn' : 'ok');
        } else {
            addLog('No se pudo cambiar la conexión: ' + (data.message || resp.status), 'err');
        }
    } catch (e) {
        addLog('Error cambiando conexión: ' + e.message, 'err');
    }
}

// 2. ANULACIÓN / REVERSIÓN / ESTADO (1 O VARIAS)
async function operarFacturas(accion) {
    const raw = document.getElementById('idsAnular').value;
    const ids = raw
        .split(',')
        .map((s) => s.trim())
        .filter(Boolean);

    if (ids.length === 0) {
        alert('Ingresa al menos un ID de factura (ej. 9 o 7,8,9).');
        return;
    }

    const motivo = parseInt(document.getElementById('motivoAnulacion').value, 10);
    const resultados = [];

    for (const id of ids) {
        let url = `/api/facturas/${id}/estado-siat`;
        let method = 'GET';
        let body;

        if (accion === 'anular') {
            url = `/api/facturas/${id}/anular`;
            method = 'POST';
            body = JSON.stringify({ codigo_motivo: motivo });
        } else if (accion === 'revertir') {
            url = `/api/facturas/${id}/revertir-anulacion`;
            method = 'POST';
            body = JSON.stringify({});
        }

        try {
            const resp = await fetch(url, { method, headers: headersApi(), body });
            const data = await resp.json();
            resultados.push({ id, http: resp.status, data });

            if (resp.ok) {
                const detalle =
                    accion === 'estado'
                        ? `estado SIN = ${data.status || data.estado || JSON.stringify(data)}`
                        : data.mensaje || accion + ' OK';
                addLog(`Factura ID ${id} (${accion}): ${detalle}`, 'ok');
            } else {
                addLog(
                    `Factura ID ${id} (${accion}) HTTP ${resp.status}: ${data.error || data.mensaje || data.message || 'Error'}`,
                    'err'
                );
            }
        } catch (e) {
            addLog(`Factura ID ${id} (${accion}) falló: ${e.message}`, 'err');
        }
    }

    document.getElementById('rawResponse').textContent = JSON.stringify(resultados, null, 2);
}

// 3. CONTINGENCIAS
function actualizarInfoContingencia() {
    const sel = document.getElementById('motivoContingencia');
    const opt = sel.options[sel.selectedIndex];
    const modo = opt.dataset.modo;
    const badge = document.getElementById('badgeTipoCont');
    const help = document.getElementById('helpContingencia');

    document.getElementById('descContingencia').value = opt.text.replace(/^\d+\s*·\s*/, '');

    if (modo === 'cafc') {
        badge.className = 'badge-tipo badge-cafc';
        badge.textContent = 'CAFC (MANUAL)';
        help.textContent = 'Motivos 5 al 7: corresponden a contingencia con facturas manuales (CAFC) y rango autorizado (plazo 72 h).';
    } else {
        badge.className = 'badge-tipo badge-offline';
        badge.textContent = 'OFFLINE';
        help.textContent = 'Motivos 1 al 4: emisión offline computarizada sin CAFC (plazo 48 h para reconciliar paquete).';
    }
}

async function registrarEventoSignificativo() {
    try {
        const base = JSON.parse(document.getElementById('jsonBody').value);
        const motivo = parseInt(document.getElementById('motivoContingencia').value, 10);
        const descripcion = document.getElementById('descContingencia').value.trim();

        const payload = {
            emisor_nit: base.emisor_nit,
            codigo_motivo: motivo,
            descripcion,
        };

        const resp = await fetch('/api/eventos-significativos', {
            method: 'POST',
            headers: headersApi(),
            body: JSON.stringify(payload),
        });
        const data = await resp.json();
        document.getElementById('rawResponse').textContent = JSON.stringify(data, null, 2);

        if (resp.ok) {
            addLog(`Evento significativo (Motivo ${motivo}) registrado.`, 'ok');
        } else {
            addLog(`Evento Motivo ${motivo} HTTP ${resp.status}: ${data.error || data.message || 'Revisar respuesta'}`, 'err');
        }
    } catch (e) {
        addLog('Error registrando evento: ' + e.message, 'err');
    }
}

async function procesarContingencias() {
    addLog('Ejecutando siat:procesar-contingencias...', 'warn');
    try {
        const resp = await fetch('/api/dev/contingencias/procesar', {
            method: 'POST',
            headers: headersApi(),
            body: JSON.stringify({}),
        });
        const data = await resp.json();
        document.getElementById('rawResponse').textContent = JSON.stringify(data, null, 2);
        addLog('Reconciliación: ' + (data.salida || data.message || 'Completado'), data.exito ? 'ok' : 'err');
    } catch (e) {
        addLog('Error al reconciliar: ' + e.message, 'err');
    }
}

// 4. ENVÍO MASIVO
async function enviarMasivo() {
    const btn = document.getElementById('btnMasivo');
    const cantidad = Math.max(1, Math.min(50, parseInt(document.getElementById('cantidadMasiva').value || '3', 10)));
    const modo = document.getElementById('modoMasivo').value;

    let base;
    try {
        base = JSON.parse(document.getElementById('jsonBody').value);
    } catch {
        alert('El JSON de la izquierda tiene un error de sintaxis.');
        return;
    }

    btn.disabled = true;
    const stamp = Date.now();
    const resultados = [];

    try {
        if (modo === 'lote') {
            const facturas = [];
            for (let i = 1; i <= cantidad; i++) {
                const clon = structuredClone(base);
                clon.referencia_externa = `LOTE-${stamp}-${i}`;
                if (clon.cliente) {
                    clon.cliente.nombre_razon_social = `${base.cliente?.nombre_razon_social || 'Cliente'} #${i}`;
                }
                facturas.push(clon);
            }

            addLog(`Enviando lote de ${cantidad} facturas a POST /api/facturas/lote...`, 'warn');
            const resp = await fetch('/api/facturas/lote', {
                method: 'POST',
                headers: headersApi(),
                body: JSON.stringify({ emisor_nit: base.emisor_nit, facturas }),
            });
            const data = await resp.json();
            document.getElementById('rawResponse').textContent = JSON.stringify(data, null, 2);

            if (resp.ok) {
                const lista = data.resultados || data.facturas || [];
                lista.forEach((item) => {
                    const id = item?.factura?.id || item?.id;
                    if (id) agregarIdALista(id);
                });
                addLog(`Lote procesado (HTTP ${resp.status}).`, 'ok');
            } else {
                addLog(`Error en lote (HTTP ${resp.status}): ${data.message || data.error || 'Revisar JSON'}`, 'err');
            }
        } else {
            addLog(`Iniciando envío en ráfaga de ${cantidad} facturas...`, 'warn');
            for (let i = 1; i <= cantidad; i++) {
                const clon = structuredClone(base);
                clon.referencia_externa = `MASIVO-${stamp}-${i}`;
                if (clon.cliente) {
                    clon.cliente.nombre_razon_social = `${base.cliente?.nombre_razon_social || 'Cliente'} #${i}`;
                }

                const resp = await fetch('/api/facturas', {
                    method: 'POST',
                    headers: headersApi(),
                    body: JSON.stringify(clon),
                });
                const data = await resp.json();
                resultados.push({ indice: i, http: resp.status, data });

                if (resp.ok && data.factura) {
                    agregarIdALista(data.factura.id);
                    addLog(
                        `[${i}/${cantidad}] Factura #${data.factura.numero} (ID ${data.factura.id}) -> ${data.factura.siat_estado}`,
                        data.factura.siat_estado === 'offline' ? 'warn' : 'ok'
                    );
                } else {
                    addLog(`[${i}/${cantidad}] Error HTTP ${resp.status}: ${data.error || data.message || 'Falló'}`, 'err');
                }
            }
            document.getElementById('rawResponse').textContent = JSON.stringify(resultados, null, 2);
        }
    } catch (e) {
        addLog('Error en envío masivo: ' + e.message, 'err');
    } finally {
        btn.disabled = false;
    }
}

// INICIALIZACIÓN Y EVENTOS
document.addEventListener('DOMContentLoaded', () => {
    const savedKey = localStorage.getItem(STORAGE_KEY) || '';
    document.getElementById('apiKey').value = savedKey;
    document.getElementById('jsonBody').value = JSON.stringify(PAYLOAD_BASE, null, 2);

    document.getElementById('btnEnviar').addEventListener('click', enviarFactura);
    document.getElementById('btnNuevaRef').addEventListener('click', nuevaReferencia);
    document.getElementById('btnAgregarProd').addEventListener('click', agregarProductoDemo);

    document.getElementById('btnCortarRed').addEventListener('click', () => cambiarConexion(true));
    document.getElementById('btnActivarRed').addEventListener('click', () => cambiarConexion(false));

    document.getElementById('btnAnular').addEventListener('click', () => operarFacturas('anular'));
    document.getElementById('btnRevertir').addEventListener('click', () => operarFacturas('revertir'));
    document.getElementById('btnVerEstado').addEventListener('click', () => operarFacturas('estado'));

    document.getElementById('motivoContingencia').addEventListener('change', actualizarInfoContingencia);
    document.getElementById('btnAbrirEvento').addEventListener('click', registrarEventoSignificativo);
    document.getElementById('btnProcesarCont').addEventListener('click', procesarContingencias);

    document.getElementById('btnMasivo').addEventListener('click', enviarMasivo);
    document.getElementById('btnLimpiarLog').addEventListener('click', limpiarLog);

    actualizarInfoContingencia();
    consultarConexion();
});