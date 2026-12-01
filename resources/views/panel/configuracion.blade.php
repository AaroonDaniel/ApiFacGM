<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de Configuración — ApiFacGM</title>
    @vite(['resources/css/panel-configuracion.css', 'resources/js/panel-configuracion.js'])
</head>

<body>

    <div class="topbar">
        <div class="topbar-inner">
            <div class="brand-row">
                <div class="brand-title">
                    <h1>ApiFacGM — Configuración Rápida Local</h1>
                    <p>Flujo guiado en 4 pasos para habilitar sistemas, emisores, cajas y credenciales SIAT</p>
                </div>
                <a href="/test-factura.html" class="btn-tester">Probar Emisión &rarr;</a>
            </div>

            <nav class="step-nav" aria-label="Pasos de configuración">
                <button type="button" class="step-tab active" data-tab="paso-1" onclick="cambiarPaso('paso-1')">
                    <span class="step-num">1</span>
                    <span>Crear Sistema</span>
                </button>
                <button type="button" class="step-tab" data-tab="paso-2" onclick="cambiarPaso('paso-2')">
                    <span class="step-num">2</span>
                    <span>Crear Emisor</span>
                </button>
                <button type="button" class="step-tab" data-tab="paso-3" onclick="cambiarPaso('paso-3')">
                    <span class="step-num">3</span>
                    <span>Crear Caja / PDV</span>
                </button>
                <button type="button" class="step-tab" data-tab="paso-4" onclick="cambiarPaso('paso-4')">
                    <span class="step-num">4</span>
                    <span>CUIS, CUFD y Catálogos</span>
                </button>
                <button type="button" class="step-tab" data-tab="paso-estado" onclick="cambiarPaso('paso-estado')">
                    <span class="step-num">&#10003;</span>
                    <span>Estado y Vinculación</span>
                </button>
            </nav>
        </div>
    </div>

    <main class="container">
        @if(session('success'))
        <div class="alert alert-success">
            <strong>{{ session('success') }}</strong>
            @if(session('generated_apikey'))
            <div style="margin-top: 6px; font-size: 13px;">
                Haz clic en la caja y presiona <strong>Ctrl + C</strong> para copiar la API Key:
            </div>
            <div class="key-box">
                <input type="text" id="generatedApiKey" value="{{ session('generated_apikey') }}" readonly onclick="this.select();">
            </div>
            @endif

            @if(session('artisan_output'))
            <div class="terminal-log">{{ session('artisan_output') }}</div>
            @endif
        </div>
        @endif

        @if($errors->any())
        <div class="alert alert-error">
            <strong>Revisa los datos ingresados:</strong>
            <ul style="margin: 6px 0 0 18px; padding: 0;">
                @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
        @endif

        <!-- PASO 1: CREAR SISTEMA CLIENTE -->
        <section id="paso-1" class="step-panel active">
            <div class="card">
                <div class="card-header">
                    <h2>Paso 1 · Registrar Sistema Cliente y Generar API Key</h2>
                    <span>Tabla: <code>sistemas_cliente</code></span>
                </div>
                <form action="{{ route('panel.sistemas.store') }}" method="POST">
                    @csrf
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="siscod">Código del Sistema (siscod)</label>
                            <input type="text" id="siscod" name="siscod" value="{{ old('siscod') }}" placeholder=" " required>

                        </div>
                        <div class="form-group">
                            <label for="sisnom">Nombre del Sistema (sisnom)</label>
                            <input type="text" id="sisnom" name="sisnom" value="{{ old('sisnom') }}" placeholder=" " required>
                            <small>Nombre descriptivo para identificarlo fácilmente.</small>
                        </div>

                    </div>
                    <div class="actions">
                        <button type="submit" class="btn btn-emerald">Crear Sistema</button>
                        <button type="button" class="btn btn-siguiente" onclick="cambiarPaso('paso-2')">Siguiente</button>
                    </div>
                </form>
            </div>

            <div class="card">
                <div class="card-header">
                    <h2>Sistemas Registrados</h2>
                    <span>{{ $sistemas->count() }} registrados</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Código</th>
                                <th>Nombre</th>
                                <th>Estado</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($sistemas as $sis)
                            <tr>
                                <td>#{{ $sis->sisid }}</td>
                                <td><code>{{ $sis->siscod }}</code></td>
                                <td>{{ $sis->sisnom }}</td>
                                <td>
                                    @if($sis->sisest)
                                    <span class="badge badge-ok">Activo</span>
                                    @else
                                    <span class="badge badge-err">Inactivo</span>
                                    @endif
                                </td>
                                <td style="white-space:nowrap;">
                                    <button type="button" class="btn btn-sm btn-emerald btn-recuperar-key"
                                        data-key="{{ $sis->sisapikey }}">
                                        Ver
                                    </button>

                                    <form action="{{ route('panel.sistemas.toggle-estado', $sis->sisid) }}" method="POST" style="display:inline;">
                                        @csrf
                                        @method('PATCH')
                                        @if($sis->sisest)
                                        <button type="submit" class="btn btn-sm btn-inactivar">Inactivar</button>
                                        @else
                                        <button type="submit" class="btn btn-sm btn-emerald">Activar</button>
                                        @endif
                                    </form>

                                    <form action="{{ route('panel.sistemas.destroy', $sis->sisid) }}" method="POST" style="display:inline;">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-danger">Eliminar</button>
                                    </form>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="5" style="text-align:center; color:var(--muted);">Aún no hay sistemas registrados.</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <!-- Caja separada para mostrar y copiar con Ctrl + C la API Key -->
                <div id="cajaApiKeySeparada" style="display:none; margin-top:16px; padding:14px 16px; border:1px solid #cbd5e1; border-radius:10px; background:#f8fafc;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                        <strong style="font-size:13px;">API Key del sistema (<span id="labelSistemaKey"></span>)</strong>
                        <button type="button" class="btn btn-sm btn-danger" onclick="ocultarCajaApiKey()">Ocultar</button>
                    </div>
                    <input type="text" id="inputApiKeyCopiar" readonly
                        style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:12px; background:#fff;"
                        onclick="this.select();">
                </div>
            </div>
        </section>

        <!-- PASO 2: CREAR / ACTUALIZAR EMISOR -->
        <section id="paso-2" class="step-panel">
            <div class="card">
                <div class="card-header">
                    <h2>Paso 2 · Registrar o Actualizar Emisor (Empresa / Cliente)</h2>
                </div>
                <form action="{{ route('panel.emisores.store') }}" method="POST">
                    @csrf
                    <div class="form-grid">
                        <div class="form-group full">
                            <label for="sisid">Sistema Cliente Asignado (Exclusividad)</label>
                            <select id="sisid" name="sisid">
                                <option value="">-- Compartido (abierto a cualquier sistema con API key válida) --</option>
                                @foreach($sistemas as $sis)
                                <option value="{{ $sis->sisid }}" {{ old('sisid') == $sis->sisid ? 'selected' : '' }}>
                                    {{ $sis->siscod }} — {{ $sis->sisnom }} (ID #{{ $sis->sisid }})
                                </option>
                                @endforeach
                            </select>
                        
                        </div>

                        <div class="form-group">
                            <label for="eminit">NIT Emisor (eminit &rarr; <code>nit</code> en SIAT)</label>
                            <input type="text" id="eminit" name="eminit" value="{{ old('eminit') }}" placeholder="Ej. 3327479013" required>
                        </div>
                        <div class="form-group">
                            <label for="emisis">Código de Sistema SIN (emisis &rarr; <code>codigoSistema</code> en SIAT)</label>
                            <input type="text" id="emisis" name="emisis" value="{{ old('emisis') }}" placeholder="Ej. 374B233CE8BE03F8430F" required>
                        </div>

                        <div class="form-group full">
                            <label for="emirazsoc">Razón Social (emirazsoc)</label>
                            <input type="text" id="emirazsoc" name="emirazsoc" value="{{ old('emirazsoc') }}" placeholder="Ej. Empresa Prueba S.R.L." required>
                        </div>

                        <div class="form-group">
                            <label for="emimun">Municipio (emimun)</label>
                            <input type="text" id="emimun" name="emimun" value="{{ old('emimun', 'La Paz') }}" required>
                        </div>
                        <div class="form-group">
                            <label for="emitel">Teléfono (emitel)</label>
                            <input type="text" id="emitel" name="emitel" value="{{ old('emitel') }}" placeholder="Opcional">
                        </div>

                        <div class="form-group full">
                            <label for="emidir">Dirección (emidir)</label>
                            <input type="text" id="emidir" name="emidir" value="{{ old('emidir') }}" placeholder="Ej. Av. Camacho #1400" required>
                        </div>

                        <div class="form-group">
                            <label for="emisuc">Sucursal Principal (emisuc)</label>
                            <input type="number" id="emisuc" name="emisuc" value="{{ old('emisuc', 0) }}" min="0" required>
                        </div>
                        <div class="form-group">
                            <label for="emipdv">Punto de Venta Principal (emipdv)</label>
                            <input type="number" id="emipdv" name="emipdv" value="{{ old('emipdv', 0) }}" min="0" required>
                        </div>

                        <div class="form-group">
                            <label for="emimod">Modalidad SIAT (emimod &rarr; <code>codigoModalidad</code>)</label>
                            <select id="emimod" name="emimod">
                                <option value="2" {{ old('emimod', 2) == 2 ? 'selected' : '' }}>2 — Computarizada en Línea</option>
                                <option value="1" {{ old('emimod') == 1 ? 'selected' : '' }}>1 — Electrónica en Línea</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="emiamb">Ambiente SIAT (emiamb &rarr; <code>codigoAmbiente</code>)</label>
                            <select id="emiamb" name="emiamb">
                                <option value="2" {{ old('emiamb', 2) == 2 ? 'selected' : '' }}>Piloto /   Pruebas</option>
                            
                            </select>
                        </div>

                        <div class="form-group full">
                            <label for="emitoken">Token Delegado SIAT (emitoken)</label>
                            <textarea id="emitoken" name="emitoken" rows="3" placeholder="Pegar aquí el token delegado del SIAT" required>{{ old('emitoken') }}</textarea>
                        </div>
                    </div>
                    <div class="actions">
                        <button type="button" class="btn btn-atras" onclick="cambiarPaso('paso-1')">Anterior</button>
                        <button type="submit" class="btn btn-emerald">Guardar Emisor</button>
                        <button type="button" class="btn btn-siguiente" onclick="cambiarPaso('paso-3')">Siguiente</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- PASO 3: CREAR CAJA / PUNTO DE VENTA -->
        <section id="paso-3" class="step-panel">
            <div class="card">
                <div class="card-header">
                    <h2>Paso 3 · Crear Caja / Punto de Venta</h2>
                    
                </div>
      
                <form action="{{ route('panel.puntos-venta.store') }}" method="POST">
                    @csrf
                    <div class="form-grid">
                        <div class="form-group full">
                            <label for="pv_emiid">Emisor (hereda NIT, Código Sistema, Modalidad y Ambiente)</label>
                            <select id="pv_emiid" name="emiid" required>
                                <option value="">-- Selecciona un emisor --</option>
                                @foreach($emisores as $emi)
                                <option
                                    value="{{ $emi->emiid }}"
                                    data-nit="{{ $emi->eminit }}"
                                    data-sistema="{{ $emi->emisis }}"
                                    data-ambiente="{{ $emi->emiamb }}"
                                    data-modalidad="{{ $emi->emimod }}"
                                    {{ old('emiid') == $emi->emiid ? 'selected' : '' }}>
                                    NIT {{ $emi->eminit }} — {{ $emi->emirazsoc }} (Amb: {{ $emi->emiamb }} / Mod: {{ $emi->emimod }})
                                </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="pvsuc">Código de Sucursal (pvsuc &rarr; <code>codigoSucursal</code>)</label>
                            <input type="number" id="pvsuc" name="pvsuc" value="{{ old('pvsuc', 0) }}" min="0" required>
                        </div>
                        <div class="form-group">
                            <label for="pvpdv">Código de Punto de Venta / Caja (pvpdv &rarr; <code>codigoPuntoVenta</code>)</label>
                            <input type="number" id="pvpdv" name="pvpdv" value="{{ old('pvpdv', 0) }}" min="0" required>
                        </div>
                        <div class="form-group full">
                            <label for="secultimo">Último Número de Factura Emitido (secultimo en <code>secuencias</code>)</label>
                            <input type="number" id="secultimo" name="secultimo" value="{{ old('secultimo', 0) }}" min="0" required>
                            <small>Si empieza desde cero, deja 0 para que la primera factura emitida en esta caja sea la #1.</small>
                        </div>
                    </div>

                    <!-- Vista Previa de Parámetros SIAT para esta Caja -->
                    <div class="siat-preview">
                        <div class="siat-preview-title">
                            <span>Vista Previa de Parámetros SIAT (SolicitudCuis / getBaseParameters)</span>
                            <span>Se envían al pedir CUIS o CUFD para esta caja</span>
                        </div>
                        <div class="siat-params-grid">
                            <div class="siat-param-item"><span>nit</span><strong id="prev_nit">-</strong></div>
                            <div class="siat-param-item"><span>codigoSistema</span><strong id="prev_sistema">-</strong></div>
                            <div class="siat-param-item"><span>codigoAmbiente</span><strong id="prev_ambiente">-</strong></div>
                            <div class="siat-param-item"><span>codigoModalidad</span><strong id="prev_modalidad">-</strong></div>
                            <div class="siat-param-item"><span>codigoSucursal</span><strong id="prev_sucursal">0</strong></div>
                            <div class="siat-param-item"><span>codigoPuntoVenta</span><strong id="prev_pdv">0</strong></div>
                        </div>
                    </div>

                    <div class="actions">
                        <button type="button" class="btn btn-atras" onclick="cambiarPaso('paso-2')">Atrás</button>
                        <button type="submit" class="btn btn-emerald">Crear Caja y Secuencia</button>
                        <button type="button" class="btn btn-siguiente" onclick="cambiarPaso('paso-4')">Siguiente</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- PASO 4: CUIS, CUFD Y SINCRONIZACIÓN DE CATÁLOGOS -->
        <section id="paso-4" class="step-panel">
            <div class="grid-2">
                <!-- 4A. CUIS -->
                <div class="card">
                    <div class="card-header">
                        <h2>4A · Registrar o Solicitar CUIS</h2>
                        <span>Tabla: <code>siat_codigos</code></span>
                    </div>
                    <form action="{{ route('panel.siat.cuis') }}" method="POST">
                        @csrf
                        <div class="form-grid">
                            <div class="form-group full">
                                <label>Emisor</label>
                                <select name="emiid" required>
                                    @foreach($emisores as $emi)
                                    <option value="{{ $emi->emiid }}">NIT {{ $emi->eminit }} — {{ $emi->emirazsoc }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Sucursal (<code>codigoSucursal</code>)</label>
                                <input type="number" name="sucursal" value="0" min="0" required>
                            </div>
                            <div class="form-group">
                                <label>Punto de Venta (<code>codigoPuntoVenta</code>)</label>
                                <input type="number" name="pdv" value="0" min="0" required>
                            </div>
                            <div class="form-group full">
                                <label>Modo de Obtención</label>
                                <select name="modo" id="modoCuis">
                                    <option value="manual" selected>Ingresar CUIS manualmente (ya obtenido en portal SIAT)</option>
                                    <option value="siat">Solicitar automáticamente al SIAT vía SOAP</option>
                                </select>
                            </div>
                            <div class="form-group" id="grupoCuisValor">
                                <label>Código CUIS</label>
                                <input type="text" name="cuis_manual" placeholder="Ej. 9BDCABFB">
                            </div>
                            <div class="form-group" id="grupoCuisVenc">
                                <label>Fecha de Vigencia / Vencimiento (opcional)</label>
                                <input type="text" name="vencimiento" placeholder="Ej. 2027-11-17 o vacío (+1 año)">
                                <small>No es obligatorio: si lo dejas vacío se asigna automáticamente +1 año.</small>
                            </div>
                        </div>
                        <div class="actions">
                            <button type="submit" class="btn btn-emerald">Guardar / Obtener CUIS</button>
                        </div>
                    </form>
                </div>

                <!-- 4B. CUFD + CATÁLOGOS -->
                <div>
                    <div class="card">
                        <div class="card-header">
                            <h2>4B · Generar / Renovar CUFD Diario</h2>
                            <span>Requiere CUIS vigente</span>
                        </div>
                        <form action="{{ route('panel.siat.cufd') }}" method="POST">
                            @csrf
                            <div class="form-grid">
                                <div class="form-group full">
                                    <label>Emisor</label>
                                    <select name="emiid" required>
                                        @foreach($emisores as $emi)
                                        <option value="{{ $emi->emiid }}">NIT {{ $emi->eminit }} — {{ $emi->emirazsoc }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label>Sucursal (<code>codigoSucursal</code>)</label>
                                    <input type="number" name="sucursal" value="0" min="0" required>
                                </div>
                                <div class="form-group">
                                    <label>Punto de Venta (<code>codigoPuntoVenta</code>)</label>
                                    <input type="number" name="pdv" value="0" min="0" required>
                                </div>
                            </div>
                            <div class="actions">
                                <button type="submit" class="btn btn-emerald">Generar / Renovar CUFD</button>
                            </div>
                        </form>
                    </div>

                    <div class="card">
                        <div class="card-header">
                            <h2>4C · Sincronizar Catálogos y Hora SIN</h2>
                            <span>Actividades, Productos, Leyendas y Unidades</span>
                        </div>
                        <p style="font-size: 13px; color: var(--muted); margin-top: 0;">
                            Descarga y actualiza desde el SIAT las actividades económicas, catálogo de productos/servicios, unidades de medida, leyendas, métodos de pago, monedas y verifica la deriva de reloj oficial.
                        </p>
                        <form action="{{ route('panel.siat.catalogos') }}" method="POST">
                            @csrf
                            <div class="actions">
                                <button type="submit" class="btn btn-emerald">Sincronizar Todos los Catálogos SIAT</button>
                                <a href="/test-factura.html" class="btn btn-emerald" style="text-decoration:none;">Ir a Emitir Factura &rarr;</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>

        <!-- RESUMEN DE ESTADO Y VINCULACIÓN -->
        <section id="paso-estado" class="step-panel">
            <div class="card">
                <div class="card-header">
                    <h2>Estado Actual de Emisores, Vinculación y Códigos SIAT</h2>
                    <span>Revisa CUIS, CUFD y sistema dueño</span>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Emisor</th>
                                <th>Sistema Asignado</th>
                                <th>Cajas (Suc / PDV)</th>
                                <th>CUIS / CUFD</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($emisores as $emi)
                            @php
                            $cuis = $codigosVigentes[$emi->emiid]['cuis'] ?? null;
                            $cufd = $codigosVigentes[$emi->emiid]['cufd'] ?? null;
                            @endphp
                            <tr>
                                <td>
                                    <strong>{{ $emi->emirazsoc }}</strong><br>
                                    <small style="color:var(--muted);">NIT: <code>{{ $emi->eminit }}</code> · Sis: <code>{{ $emi->emisis }}</code> · Amb: {{ $emi->emiamb }} · Mod: {{ $emi->emimod }}</small>
                                </td>
                                <td>
                                    <form action="{{ route('panel.emisores.vincular', $emi->emiid) }}" method="POST" style="display:flex; gap:6px; align-items:center;">
                                        @csrf
                                        <select name="sisid" style="padding:6px 8px; font-size:12px;">
                                            <option value="">Compartido (Libre)</option>
                                            @foreach($sistemas as $sis)
                                            <option value="{{ $sis->sisid }}" {{ $emi->sisid == $sis->sisid ? 'selected' : '' }}>
                                                {{ $sis->siscod }}
                                            </option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-emerald">Vincular</button>
                                    </form>
                                </td>
                                <td>
                                    @foreach($emi->puntosVenta as $pv)
                                    <span class="badge badge-ok">Suc {{ $pv->pvsuc }} / PDV {{ $pv->pvpdv }}</span>
                                    @endforeach
                                </td>
                                <td>
                                    @if($cuis)
                                    <span class="badge badge-ok">CUIS: {{ $cuis->scovalor }}</span>
                                    @else
                                    <span class="badge badge-err">Sin CUIS</span>
                                    @endif

                                    @if($cufd)
                                    <span class="badge badge-ok">CUFD hasta {{ \Carbon\Carbon::parse($cufd->scoven)->format('d/m H:i') }}</span>
                                    @else
                                    <span class="badge badge-warn">Sin CUFD</span>
                                    @endif
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="4" style="text-align:center; color:var(--muted);">No hay emisores registrados todavía.</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    </main>
</body>

</html>