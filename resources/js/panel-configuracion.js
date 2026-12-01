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
    document.getElementById('grupoCuisValor').style.display = isManual ? 'block' : 'none';
    document.getElementById('grupoCuisVenc').style.display = isManual ? 'block' : 'none';
}

function actualizarPreviewSiat() {
    const select = document.getElementById('pv_emiid');
    const sucInput = document.getElementById('pvsuc');
    const pdvInput = document.getElementById('pvpdv');
    if (!select || !sucInput || !pdvInput) return;

    const opt = select.options[select.selectedIndex];
    document.getElementById('prev_nit').textContent = opt?.dataset?.nit || '-';
    document.getElementById('prev_sistema').textContent = opt?.dataset?.sistema || '-';
    document.getElementById('prev_ambiente').textContent = opt?.dataset?.ambiente || '-';
    document.getElementById('prev_modalidad').textContent = opt?.dataset?.modalidad || '-';
    document.getElementById('prev_sucursal').textContent = sucInput.value || '0';
    document.getElementById('prev_pdv').textContent = pdvInput.value || '0';
}

window.ocultarCajaApiKey = ocultarCajaApiKey;
window.cambiarPaso = cambiarPaso;
window.toggleCuisManual = toggleCuisManual;
window.actualizarPreviewSiat = actualizarPreviewSiat;

document.addEventListener('DOMContentLoaded', function () {
    const savedTab = localStorage.getItem('apifacgm_panel_tab');
    if (savedTab && document.getElementById(savedTab)) {
        cambiarPaso(savedTab);
    }
    toggleCuisManual();
    actualizarPreviewSiat();

    document.getElementById('pv_emiid')?.addEventListener('change', actualizarPreviewSiat);
    document.getElementById('pvsuc')?.addEventListener('input', actualizarPreviewSiat);
    document.getElementById('pvpdv')?.addEventListener('input', actualizarPreviewSiat);
    document.getElementById('modoCuis')?.addEventListener('change', toggleCuisManual);
});

document.addEventListener('click', function (e) {
    const btnVer = e.target.closest('.btn-recuperar-key');
    if (!btnVer) return;

    const fila = btnVer.closest('tr');
    const codigoSistema = fila?.querySelector('td:nth-child(2) code')?.textContent?.trim() || '';
    const valor = btnVer.dataset.key || '';
    const pareceHashSha256 = /^[a-f0-9]{64}$/i.test(valor);

    const caja = document.getElementById('cajaApiKeySeparada');
    const label = document.getElementById('labelSistemaKey');
    const input = document.getElementById('inputApiKeyCopiar');

    label.textContent = codigoSistema;
    input.value = pareceHashSha256
        ? 'Registro antiguo con hash SHA-256 (no recuperable). Crea uno nuevo para ver la key.'
        : valor;

    caja.style.display = 'block';
    input.focus();
    input.select();
});

function guardarPasoActual(sectionId) {
    const seccion = document.getElementById(sectionId);
    if (!seccion) return;

    const formPrincipal = seccion.querySelector('form[action]');
    if (!formPrincipal) return;

    if (typeof formPrincipal.requestSubmit === 'function') {
        formPrincipal.requestSubmit();
    } else {
        formPrincipal.submit();
    }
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
    }, 3500);
}

window.guardarPasoActual = guardarPasoActual;

document.addEventListener('DOMContentLoaded', function () {
    const savedTab = localStorage.getItem('apifacgm_panel_tab');
    if (savedTab && document.getElementById(savedTab)) {
        cambiarPaso(savedTab);
    }
    toggleCuisManual();
    actualizarPreviewSiat();
    autoOcultarAlertas();

    document.getElementById('pv_emiid')?.addEventListener('change', actualizarPreviewSiat);
    document.getElementById('pvsuc')?.addEventListener('input', actualizarPreviewSiat);
    document.getElementById('pvpdv')?.addEventListener('input', actualizarPreviewSiat);
    document.getElementById('modoCuis')?.addEventListener('change', toggleCuisManual);
});