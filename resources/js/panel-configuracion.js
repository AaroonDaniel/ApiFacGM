function ocultarCajaApiKey() {
    const caja = document.getElementById('cajaApiKeySeparada');
    if (caja) caja.style.display = 'none';
}

function cambiarPaso(tabId) {
    document.querySelectorAll('.step-tab').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.tab === tabId);
    });
    document.querySelectorAll('.step-panel').forEach(panel => {
        panel.classList.toggle('active', panel.id === tabId);
    });
    localStorage.setItem('apifacgm_panel_tab', tabId);
}

function toggleCuisManual() {
    const modo = document.getElementById('modoCuis');
    if (!modo) return;
    const isManual = modo.value === 'manual';
    const grupoValor = document.getElementById('grupoCuisValor');
    const grupoVenc = document.getElementById('grupoCuisVenc');
    if (grupoValor) grupoValor.style.display = isManual ? 'block' : 'none';
    if (grupoVenc) grupoVenc.style.display = isManual ? 'block' : 'none';
}

function generarSlugSistema(texto) {
    return (texto || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toUpperCase()
        .replace(/[^A-Z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 44);
}

function actualizarPreviewSiat() {
    const select = document.getElementById('pv_emiid');
    const sucInput = document.getElementById('pvsuc');
    const pdvInput = document.getElementById('pvpdv');
    if (!select || !sucInput || !pdvInput) return;

    const opt = select.options[select.selectedIndex];
    const amb = opt?.dataset?.ambiente;
    const mod = opt?.dataset?.modalidad;

    document.getElementById('prev_nit').textContent = opt?.dataset?.nit || '-';
    document.getElementById('prev_sistema').textContent = opt?.dataset?.sistema || '-';
    document.getElementById('prev_ambiente').textContent = amb === '1' ? 'Producción' : (amb === '2' ? 'Piloto' : '-');
    document.getElementById('prev_modalidad').textContent = mod === '1' ? 'Electrónica' : (mod === '2' ? 'Computarizada' : '-');
    document.getElementById('prev_sucursal').textContent = sucInput.value || '0';
    document.getElementById('prev_pdv').textContent = pdvInput.value || '0';
}

function seleccionarCajaEnPaso4(emiid, sucursal, pdv) {
    const campos = [
        ['cuis_emiid', emiid],
        ['cuis_sucursal', sucursal],
        ['cuis_pdv', pdv],
        ['cufd_emiid', emiid],
        ['cufd_sucursal', sucursal],
        ['cufd_pdv', pdv],
    ];

    campos.forEach(([id, val]) => {
        const el = document.getElementById(id);
        if (el) el.value = String(val);
    });

    cambiarPaso('paso-4');
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function autoOcultarAlertas() {
    const alertas = document.querySelectorAll('.alert-auto-hide');
    if (!alertas.length) return;

    setTimeout(() => {
        alertas.forEach(alerta => {
            alerta.classList.add('is-hiding');
            setTimeout(() => {
                alerta.style.display = 'none';
            }, 350);
        });
    }, 4000);
}

window.ocultarCajaApiKey = ocultarCajaApiKey;
window.cambiarPaso = cambiarPaso;
window.toggleCuisManual = toggleCuisManual;
window.actualizarPreviewSiat = actualizarPreviewSiat;
window.seleccionarCajaEnPaso4 = seleccionarCajaEnPaso4;

document.addEventListener('DOMContentLoaded', function () {
    const main = document.querySelector('main[data-active-tab]');
    const serverTab = main?.dataset?.activeTab;
    const savedTab = localStorage.getItem('apifacgm_panel_tab');
    const tabInicial = (serverTab && document.getElementById(serverTab))
        ? serverTab
        : (savedTab && document.getElementById(savedTab) ? savedTab : 'paso-1');

    cambiarPaso(tabInicial);
    toggleCuisManual();
    actualizarPreviewSiat();
    autoOcultarAlertas();

    // Autocompleta el identificador interno en Paso 1 mientras el usuario no lo edite manualmente.
    const inputNombre = document.getElementById('sisnom');
    const inputCodigo = document.getElementById('siscod');
    if (inputNombre && inputCodigo) {
        let editadoManual = inputCodigo.value.trim() !== '';
        inputCodigo.addEventListener('input', () => {
            editadoManual = inputCodigo.value.trim() !== '';
        });
        inputNombre.addEventListener('input', () => {
            if (!editadoManual) {
                inputCodigo.placeholder = generarSlugSistema(inputNombre.value) || 'Se generará automáticamente';
            }
        });
    }

    document.getElementById('pv_emiid')?.addEventListener('change', actualizarPreviewSiat);
    document.getElementById('pvsuc')?.addEventListener('input', actualizarPreviewSiat);
    document.getElementById('pvpdv')?.addEventListener('input', actualizarPreviewSiat);
    document.getElementById('modoCuis')?.addEventListener('change', toggleCuisManual);
});

document.addEventListener('click', function (e) {
    const btnVer = e.target.closest('.btn-recuperar-key');
    if (btnVer) {
        const nombreSistema = btnVer.dataset.nombre || '';
        const valor = btnVer.dataset.key || '';
        const pareceHashSha256 = /^[a-f0-9]{64}$/i.test(valor);

        const caja = document.getElementById('cajaApiKeySeparada');
        const label = document.getElementById('labelSistemaKey');
        const input = document.getElementById('inputApiKeyCopiar');

        label.textContent = nombreSistema;
        input.value = pareceHashSha256
            ? 'Registro con hash SHA-256 (no recuperable). Usa "Regenerar Key" para obtener una nueva.'
            : valor;

        caja.style.display = 'block';
        input.focus();
        input.select();
        return;
    }

    const btnUsarCaja = e.target.closest('.btn-usar-caja');
    if (btnUsarCaja) {
        seleccionarCajaEnPaso4(
            btnUsarCaja.dataset.emiid,
            btnUsarCaja.dataset.sucursal,
            btnUsarCaja.dataset.pdv
        );
    }
});