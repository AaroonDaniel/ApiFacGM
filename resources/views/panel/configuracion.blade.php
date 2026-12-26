<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Panel de Configuración — ApiFacGM</title>
    @vite(['resources/css/panel-configuracion.css', 'resources/js/panel-configuracion.js'])

</head>

<body>
    @php
    $codigosPorCaja = $codigosPorCaja ?? [];
    $secuenciasPorCaja = $secuenciasPorCaja ?? [];
    $cajaSel = session('selected_caja', []);
    $selEmiId = old('emiid', $cajaSel['emiid'] ?? ($emisores->first()?->emiid ?? ''));
    $selSuc = old('sucursal', old('pvsuc', $cajaSel['sucursal'] ?? 0));
    $selPdv = old('pdv', old('pvpdv', $cajaSel['pdv'] ?? 0));
    @endphp

    <div class="topbar">
        <div class="topbar-inner">
            <div class="brand-row">
                <div class="brand-title">
                    <h1>ApiFacGM — Consola de Configuración</h1>
                    <p>Configura sistemas cliente, emisores, sucursales/cajas y credenciales SIAT en 4 pasos</p>
                </div>
                <a href="{{ route('dev.test-factura') }}" class="btn-tester">Probar Emisión &rarr;</a>
            </div>

            <nav class="step-nav" aria-label="Pasos de configuración">
                <button type="button" class="step-tab active" data-tab="paso-1" onclick="cambiarPaso('paso-1')">
                    <span class="step-num">1</span>
                    <span>Sistemas Cliente</span>
                </button>
                <button type="button" class="step-tab" data-tab="paso-2" onclick="cambiarPaso('paso-2')">
                    <span class="step-num">2</span>
                    <span>Emisor</span>
                </button>
                <button type="button" class="step-tab" data-tab="paso-3" onclick="cambiarPaso('paso-3')">
                    <span class="step-num">3</span>
                    <span>Sucursales y Cajas</span>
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

    <main class="container" data-active-tab="{{ session('active_tab', '') }}">
        @if(session('success'))
        <div class="alert alert-success">
            <strong>{{ session('success') }}</strong>
            @if(session('generated_apikey'))
            <div style="margin-top: 6px; font-size: 13px;">
                Guarda esta API Key ahora. Haz clic en la caja y presiona <strong>Ctrl + C</strong> para copiarla:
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

        @if(session('info'))
        <div class="alert alert-info">
            <strong>{{ session('info') }}</strong>
        </div>
        @endif

        @if(session('warning'))
        <div class="alert alert-warning">
            <strong>{{ session('warning') }}</strong>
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

        <div class="panel-box">
            <div class="step-nav-arrows">
                <button type="button" id="btnPasoAnterior" class="btn-nav-step" onclick="navegarPaso(-1)">&larr; Anterior</button>
                <button type="button" id="btnPasoSiguiente" class="btn-nav-step" onclick="navegarPaso(1)">Siguiente &rarr;</button>
            </div>

            <!-- PASO 1: SISTEMAS CLIENTE -->
            <section id="paso-1" class="step-panel active">
                <div class="card">
                    <div class="card-header">
                        <h2>Paso 1 · Registrar Sistema Cliente y Generar API Key</h2>
                        <span>Aplicación que consumirá la API</span>
                    </div>
                    <form action="{{ route('panel.sistemas.store') }}" method="POST">
                        @csrf
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="sisnom">Nombre del Sistema</label>
                                <input type="text" id="sisnom" name="sisnom" value="{{ old('sisnom') }}" placeholder="Ej. Sistema Hotel San Antonio" required>
                                <small>Nombre de la aplicación o módulo que se conectará a esta API.</small>
                            </div>
                            <div class="form-group">
                                <label for="siscod">Identificador Interno <span style="font-weight:400; color:var(--muted);">(opcional)</span></label>
                                <input type="text" id="siscod" name="siscod" value="{{ old('siscod') }}" placeholder="Se generará automáticamente">
                                <small>No es el código de Impuestos: sirve solo para identificar el origen de las facturas. Si lo dejas vacío se crea solo.</small>
                            </div>
                        </div>
                        <div class="actions">
                            <button type="submit" class="btn btn-emerald">Crear Sistema y Generar API Key</button>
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
                                    <th>Nombre</th>
                                    <th>Identificador</th>
                                    <th>Estado</th>
                                    <th>Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($sistemas as $sis)
                                <tr>
                                    <td>#{{ $sis->sisid }}</td>
                                    <td><strong>{{ $sis->sisnom }}</strong></td>
                                    <td><code>{{ $sis->siscod }}</code></td>
                                    <td>
                                        @if($sis->sisest)
                                        <span class="badge badge-ok">Activo</span>
                                        @else
                                        <span class="badge badge-err">Inactivo</span>
                                        @endif
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <button type="button" class="btn btn-sm btn-emerald btn-recuperar-key"
                                            data-nombre="{{ $sis->sisnom }}"
                                            data-key="{{ $sis->sisapikey }}">
                                            Ver Key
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
                                            <button type="submit" class="btn btn-sm btn-danger"
                                                onclick="return confirm('¿Eliminar este sistema cliente?');">
                                                Eliminar
                                            </button>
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

                    <div id="cajaApiKeySeparada" style="display:none; margin-top:16px; padding:14px 16px; border:1px solid #cbd5e1; border-radius:10px; background:#f8fafc;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                            <strong style="font-size:13px;">API Key — <span id="labelSistemaKey"></span></strong>
                            <button type="button" class="btn btn-sm btn-emerald" onclick="ocultarCajaApiKey()">Ocultar</button>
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
                        <h2>Paso 2 · Registrar o Actualizar Emisor</h2>
                        <span>Datos fiscales del contribuyente en el SIN</span>
                    </div>
                    <form action="{{ route('panel.emisores.store') }}" method="POST">
                        @csrf
                        <div class="form-grid">
                            <div class="form-group full">
                                <label for="sisid">Sistema Cliente Asignado</label>
                                <select id="sisid" name="sisid">
                                    <option value="">-- Compartido (abierto a cualquier sistema activo) --</option>
                                    @foreach($sistemas as $sis)
                                    <option value="{{ $sis->sisid }}" {{ old('sisid') == $sis->sisid ? 'selected' : '' }}>
                                        {{ $sis->sisnom }} — {{ $sis->siscod }}
                                    </option>
                                    @endforeach
                                </select>
                            </div>

                            <div class="form-group">
                                <label for="eminit">NIT del Emisor</label>
                                <input type="text" id="eminit" name="eminit" value="{{ old('eminit') }}" placeholder="Ej. 3327479013" required>
                            </div>
                            <div class="form-group">
                                <label for="emisis">Código de Sistema SIN</label>
                                <input type="text" id="emisis" name="emisis" value="{{ old('emisis') }}" placeholder="Ej. 374B233CE8BE03F8430F" required>
                            </div>

                            <div class="form-group full">
                                <label for="emirazsoc">Razón Social</label>
                                <input type="text" id="emirazsoc" name="emirazsoc" value="{{ old('emirazsoc') }}" placeholder="Ej. Hotel San Antonio S.R.L." required>
                            </div>

                            <div class="form-group">
                                <label for="emimun">Municipio</label>
                                <input type="text" id="emimun" name="emimun" value="{{ old('emimun', 'La Paz') }}" required>
                            </div>
                            <div class="form-group">
                                <label for="emitel">Teléfono</label>
                                <input type="text" id="emitel" name="emitel" value="{{ old('emitel') }}" placeholder="Opcional">
                            </div>

                            <div class="form-group full">
                                <label for="emidir">Dirección</label>
                                <input type="text" id="emidir" name="emidir" value="{{ old('emidir') }}" placeholder="Ej. Av. Camacho #1400" required>
                            </div>

                            <div class="form-group">
                                <label for="emisuc">Sucursal Principal</label>
                                <input type="number" id="emisuc" name="emisuc" value="{{ old('emisuc', 0) }}" min="0" required>
                                <small>0 corresponde a Casa Matriz.</small>
                            </div>
                            <div class="form-group">
                                <label for="emipdv">Punto de Venta Principal</label>
                                <input type="number" id="emipdv" name="emipdv" value="{{ old('emipdv', 0) }}" min="0" required>
                                <small>0 corresponde a caja sin punto de venta adicional.</small>
                            </div>

                            <div class="form-group">
                                <label for="emimod">Modalidad SIAT</label>
                                <select id="emimod" name="emimod">
                                    <option value="2" {{ old('emimod', 2) == 2 ? 'selected' : '' }}>Computarizada en Línea</option>
                                    <option value="1" {{ old('emimod') == 1 ? 'selected' : '' }}>Electrónica en Línea</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="emiamb">Ambiente SIAT</label>
                                <select id="emiamb" name="emiamb">
                                    <option value="2" {{ old('emiamb', 2) == 2 ? 'selected' : '' }}>Piloto / Pruebas</option>
                                    <option value="1" {{ old('emiamb') == 1 ? 'selected' : '' }}>Producción</option>
                                </select>
                            </div>

                            <div class="form-group full">
                                <label for="emitoken">Token Delegado SIAT</label>
                                <textarea id="emitoken" name="emitoken" rows="3" placeholder="Pega aquí el token delegado emitido por el portal SIAT" required>{{ old('emitoken') }}</textarea>
                            </div>
                        </div>
                        <div class="actions">
                            <button type="submit" class="btn btn-emerald">Guardar Emisor</button>
                        </div>
                    </form>
                </div>
            </section>

            <!-- PASO 3: SUCURSALES Y CAJAS / PUNTOS DE VENTA -->
            <section id="paso-3" class="step-panel">
                <div class="card">
                    <div class="card-header">
                        <h2>Sucursales y Cajas Registradas</h2>
                        <span>Selecciona una caja existente para configurar sus credenciales SIAT</span>
                    </div>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Emisor</th>
                                    <th>Sucursal</th>
                                    <th>Caja / PDV</th>
                                    <th>Última Factura</th>
                                    <th>CUIS</th>
                                    <th>CUFD</th>
                                    <th>Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                @php $totalCajas = 0; @endphp
                                @foreach($emisores as $emi)
                                @foreach($emi->puntosVenta as $pv)
                                @php
                                $totalCajas++;
                                $claveCaja = "{$emi->emiid}:{$pv->pvsuc}:{$pv->pvpdv}";
                                $cuisCaja = $codigosPorCaja[$claveCaja]['cuis'] ?? null;
                                $cufdCaja = $codigosPorCaja[$claveCaja]['cufd'] ?? null;
                                $secsCaja = $secuenciasPorCaja[$claveCaja] ?? [];
                                $esSeleccionada = ((string)$selEmiId === (string)$emi->emiid)
                                && ((int)$selSuc === (int)$pv->pvsuc)
                                && ((int)$selPdv === (int)$pv->pvpdv);
                                @endphp
                                <tr class="{{ $esSeleccionada ? 'fila-seleccionada' : '' }}">
                                    <td>
                                        <strong>{{ $emi->emirazsoc }}</strong><br>
                                        <small style="color:var(--muted);">NIT {{ $emi->eminit }}</small>
                                    </td>
                                    <td>
                                        {{ $pv->pvsuc === 0 ? '0 · Casa Matriz' : "Sucursal {$pv->pvsuc}" }}
                                    </td>
                                    <td>
                                        {{ $pv->pvpdv === 0 ? '0 · Principal' : "Caja / PDV {$pv->pvpdv}" }}
                                    </td>
                                    <td>
                                        @if(empty($secsCaja))
                                        <span style="color:var(--muted);">#0 (inicia en #1)</span>
                                        @else
                                        @foreach($secsCaja as $secTipo => $secUltimo)
                                        <div><small>Sector {{ $secTipo }}:</small> <strong>#{{ $secUltimo }}</strong></div>
                                        @endforeach
                                        @endif
                                    </td>
                                    <td>
                                        @if($cuisCaja)
                                        <span class="badge badge-ok">{{ $cuisCaja->scovalor }}</span>
                                        @else
                                        <span class="badge badge-err">Falta CUIS</span>
                                        @endif
                                    </td>
                                    <td>
                                        @if($cufdCaja)
                                        <span class="badge badge-ok">Hasta {{ \Carbon\Carbon::parse($cufdCaja->scoven)->format('d/m H:i') }}</span>
                                        @else
                                        <span class="badge badge-warn">Pendiente</span>
                                        @endif
                                    </td>
                                    <td style="white-space:nowrap;">
                                        <button type="button"
                                            class="btn btn-sm btn-emerald btn-usar-caja"
                                            data-emiid="{{ $emi->emiid }}"
                                            data-sucursal="{{ $pv->pvsuc }}"
                                            data-pdv="{{ $pv->pvpdv }}">
                                            Gestionar SIAT &rarr;
                                        </button>
                                    </td>
                                </tr>
                                @endforeach
                                @endforeach

                                @if($totalCajas === 0)
                                <tr>
                                    <td colspan="7" style="text-align:center; color:var(--muted);">
                                        Aún no hay sucursales ni cajas registradas. Registra un emisor en el Paso 2 primero.
                                    </td>
                                </tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header">
                        <h2>Agregar o Seleccionar Otra Sucursal / Caja Habilitada en el SIN</h2>
                        <span>Si ya existe, se selecciona sin duplicar ni sobrescribir</span>
                    </div>
                    <form action="{{ route('panel.puntos-venta.store') }}" method="POST">
                        @csrf
                        <div class="form-grid">
                            <div class="form-group full">
                                <label for="pv_emiid">Emisor</label>
                                <select id="pv_emiid" name="emiid" required>
                                    <option value="">-- Selecciona un emisor --</option>
                                    @foreach($emisores as $emi)
                                    <option
                                        value="{{ $emi->emiid }}"
                                        data-nit="{{ $emi->eminit }}"
                                        data-sistema="{{ $emi->emisis }}"
                                        data-ambiente="{{ $emi->emiamb }}"
                                        data-modalidad="{{ $emi->emimod }}"
                                        {{ (string)$selEmiId === (string)$emi->emiid ? 'selected' : '' }}>
                                        NIT {{ $emi->eminit }} — {{ $emi->emirazsoc }} ({{ $emi->emiamb == 1 ? 'Producción' : 'Piloto' }})
                                    </option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="pvsuc">Código de Sucursal</label>
                                <input type="number" id="pvsuc" name="pvsuc" value="{{ $selSuc }}" min="0" required>
                                <small>Usa el mismo código habilitado en el Padrón del SIN (0 = Casa Matriz).</small>
                            </div>
                            <div class="form-group">
                                <label for="pvpdv">Código de Punto de Venta / Caja</label>
                                <input type="number" id="pvpdv" name="pvpdv" value="{{ $selPdv }}" min="0" required>
                                <small>Usa solo códigos de punto de venta autorizados por el SIN.</small>
                            </div>
                            <div class="form-group full">
                                <label for="secultimo">Último Número de Factura Emitido</label>
                                <input type="number" id="secultimo" name="secultimo" value="{{ old('secultimo', 0) }}" min="0" required>
                                <small>Solo aplica para cajas nuevas: deja 0 para iniciar en #1. Si la caja ya existe, su secuencia actual no se altera.</small>
                            </div>
                        </div>

                        <div class="siat-preview">
                            <div class="siat-preview-title">
                                <span>Resumen de configuración para esta caja</span>
                                <span>Parámetros que usará la pasarela ante el SIAT</span>
                            </div>
                            <div class="siat-params-grid">
                                <div class="siat-param-item"><span>NIT</span><strong id="prev_nit">-</strong></div>
                                <div class="siat-param-item"><span>Código Sistema</span><strong id="prev_sistema">-</strong></div>
                                <div class="siat-param-item"><span>Ambiente</span><strong id="prev_ambiente">-</strong></div>
                                <div class="siat-param-item"><span>Modalidad</span><strong id="prev_modalidad">-</strong></div>
                                <div class="siat-param-item"><span>Sucursal</span><strong id="prev_sucursal">0</strong></div>
                                <div class="siat-param-item"><span>Caja / PDV</span><strong id="prev_pdv">0</strong></div>
                            </div>
                        </div>

                        <div class="actions">
                            <button type="submit" class="btn btn-emerald">Registrar o Seleccionar Caja</button>
                        </div>
                    </form>
                </div>
            </section>

            <!-- PASO 4: CUIS, CUFD Y SINCRONIZACIÓN DE CATÁLOGOS -->
            <section id="paso-4" class="step-panel">
                <div class="grid-2">
                    <!-- 4A. CUIS + CUFD AUTOMÁTICO -->
                    <div class="card">
                        <div class="card-header">
                            <h2>4A · Registrar o Solicitar CUIS</h2>
                            <span>Genera el CUFD automáticamente al guardar</span>
                        </div>
                        <form action="{{ route('panel.siat.cuis') }}" method="POST">
                            @csrf
                            <div class="form-grid">
                                <div class="form-group full">
                                    <label for="cuis_emiid">Emisor</label>
                                    <select id="cuis_emiid" name="emiid" required>
                                        @foreach($emisores as $emi)
                                        <option value="{{ $emi->emiid }}" {{ (string)$selEmiId === (string)$emi->emiid ? 'selected' : '' }}>
                                            NIT {{ $emi->eminit }} — {{ $emi->emirazsoc }}
                                        </option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="cuis_sucursal">Sucursal</label>
                                    <input type="number" id="cuis_sucursal" name="sucursal" value="{{ $selSuc }}" min="0" required>
                                </div>
                                <div class="form-group">
                                    <label for="cuis_pdv">Caja / Punto de Venta</label>
                                    <input type="number" id="cuis_pdv" name="pdv" value="{{ $selPdv }}" min="0" required>
                                </div>
                                <div class="form-group full">
                                    <label for="modoCuis">Modo de Obtención</label>
                                    <select name="modo" id="modoCuis">
                                        <option value="manual" selected>Ingresar CUIS manualmente (ya obtenido en portal SIAT)</option>
                                        <option value="siat">Solicitar automáticamente al SIAT</option>
                                    </select>
                                </div>
                                <div class="form-group" id="grupoCuisValor">
                                    <label for="cuis_manual">Código CUIS</label>
                                    <input type="text" id="cuis_manual" name="cuis_manual" placeholder="Ej. 9BDCABFB">
                                </div>
                                <div class="form-group" id="grupoCuisVenc">
                                    <label for="vencimiento">Fecha de Vencimiento <span style="font-weight:400; color:var(--muted);">(opcional)</span></label>
                                    <input type="text" id="vencimiento" name="vencimiento" placeholder="Ej. 2027-11-17">
                                    <small>Si lo dejas vacío se asigna +1 año automáticamente.</small>
                                </div>
                            </div>
                            <div class="actions">
                                <button type="submit" class="btn btn-emerald">Guardar CUIS y Generar CUFD</button>
                            </div>
                        </form>
                    </div>

                    <!-- 4B. RENOVACIÓN MANUAL CUFD + CATÁLOGOS -->
                    <div>
                        <div class="card">
                            <div class="card-header">
                                <h2>4B · Renovar CUFD Manualmente</h2>
                                <span>Opcional · automático al guardar CUIS y al emitir</span>
                            </div>
                            <p style="font-size: 13px; color: var(--muted); margin-top: 0;">
                                El CUFD se genera automáticamente al guardar el CUIS y también se renueva solo cuando emites una factura otro día. Usa este botón únicamente si necesitas verificarlo o renovarlo manualmente.
                            </p>
                            <form action="{{ route('panel.siat.cufd') }}" method="POST">
                                @csrf
                                <div class="form-grid">
                                    <div class="form-group full">
                                        <label for="cufd_emiid">Emisor</label>
                                        <select id="cufd_emiid" name="emiid" required>
                                            @foreach($emisores as $emi)
                                            <option value="{{ $emi->emiid }}" {{ (string)$selEmiId === (string)$emi->emiid ? 'selected' : '' }}>
                                                NIT {{ $emi->eminit }} — {{ $emi->emirazsoc }}
                                            </option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div class="form-group">
                                        <label for="cufd_sucursal">Sucursal</label>
                                        <input type="number" id="cufd_sucursal" name="sucursal" value="{{ $selSuc }}" min="0" required>
                                    </div>
                                    <div class="form-group">
                                        <label for="cufd_pdv">Caja / Punto de Venta</label>
                                        <input type="number" id="cufd_pdv" name="pdv" value="{{ $selPdv }}" min="0" required>
                                    </div>
                                </div>
                                <div class="actions">
                                    <button type="submit" class="btn btn-emerald">Verificar / Renovar CUFD</button>
                                </div>
                            </form>
                        </div>

                        <div class="card">
                            <div class="card-header">
                                <h2>4C · Sincronizar Catálogos y Hora SIN</h2>
                                <span>Actividades, Productos, Leyendas y Unidades</span>
                            </div>
                            <p style="font-size: 13px; color: var(--muted); margin-top: 0;">
                                Descarga y actualiza desde el SIAT las actividades económicas, productos/servicios, unidades de medida, leyendas, métodos de pago, monedas y verifica la hora oficial del SIN.
                            </p>
                            <form action="{{ route('panel.siat.catalogos') }}" method="POST">
                                @csrf
                                <div class="actions">
                                    <button type="submit" class="btn btn-emerald">Sincronizar Todos los Catálogos SIAT</button>
                                    <a href="{{ route('dev.test-factura') }}" class="btn btn-emerald" style="text-decoration:none;">Ir a Emitir Factura &rarr;</a>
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
                        <h2>Estado Actual de Emisores, Vinculación y Códigos por Caja</h2>
                        <span>Vista general lista para emitir</span>
                    </div>
                    <div class="table-wrap">
                        <table>
                            <thead>
                                <tr>
                                    <th>Emisor</th>
                                    <th>Sistema Asignado</th>
                                    <th>Cajas y Estado SIAT</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($emisores as $emi)
                                <tr>
                                    <td>
                                        <strong>{{ $emi->emirazsoc }}</strong><br>
                                        <small style="color:var(--muted);">
                                            NIT: <code>{{ $emi->eminit }}</code> ·
                                            {{ $emi->emiamb == 1 ? 'Producción' : 'Piloto' }} ·
                                            {{ $emi->emimod == 1 ? 'Electrónica' : 'Computarizada' }}
                                        </small>
                                    </td>
                                    <td>
                                        <form action="{{ route('panel.emisores.vincular', $emi->emiid) }}" method="POST" style="display:flex; gap:6px; align-items:center;">
                                            @csrf
                                            <select name="sisid" style="padding:6px 8px; font-size:12px;">
                                                <option value="">Compartido (Libre)</option>
                                                @foreach($sistemas as $sis)
                                                <option value="{{ $sis->sisid }}" {{ $emi->sisid == $sis->sisid ? 'selected' : '' }}>
                                                    {{ $sis->sisnom }}
                                                </option>
                                                @endforeach
                                            </select>
                                            <button type="submit" class="btn btn-sm btn-emerald">Vincular</button>
                                        </form>
                                    </td>
                                    <td>
                                        @forelse($emi->puntosVenta as $pv)
                                        @php
                                        $claveCaja = "{$emi->emiid}:{$pv->pvsuc}:{$pv->pvpdv}";
                                        $cuisCaja = $codigosPorCaja[$claveCaja]['cuis'] ?? null;
                                        $cufdCaja = $codigosPorCaja[$claveCaja]['cufd'] ?? null;
                                        @endphp
                                        <div style="display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin-bottom:6px;">
                                            <strong>Suc {{ $pv->pvsuc }} / Caja {{ $pv->pvpdv }}:</strong>
                                            @if($cuisCaja)
                                            <span class="badge badge-ok">CUIS: {{ $cuisCaja->scovalor }}</span>
                                            @else
                                            <span class="badge badge-err">Sin CUIS</span>
                                            @endif

                                            @if($cufdCaja)
                                            <span class="badge badge-ok">CUFD hasta {{ \Carbon\Carbon::parse($cufdCaja->scoven)->format('d/m H:i') }}</span>
                                            @else
                                            <span class="badge badge-warn">Sin CUFD</span>
                                            @endif

                                            @if(!$cuisCaja || !$cufdCaja)
                                            <button type="button"
                                                class="btn btn-sm btn-siguiente btn-usar-caja"
                                                data-emiid="{{ $emi->emiid }}"
                                                data-sucursal="{{ $pv->pvsuc }}"
                                                data-pdv="{{ $pv->pvpdv }}">
                                                Completar
                                            </button>
                                            @endif
                                        </div>
                                        @empty
                                        <span style="color:var(--muted);">Sin cajas registradas</span>
                                        @endforelse
                                    </td>
                                </tr>
                                @empty
                                <tr>
                                    <td colspan="3" style="text-align:center; color:var(--muted);">No hay emisores registrados todavía.</td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>
    </main>

    <script>
        (function() {
            const PASOS = ['paso-1', 'paso-2', 'paso-3', 'paso-4', 'paso-estado'];

            function obtenerIndiceActivo() {
                const panelActivo = document.querySelector('.step-panel.active');
                const idx = panelActivo ? PASOS.indexOf(panelActivo.id) : 0;
                return idx >= 0 ? idx : 0;
            }

            function actualizarBotonesNavegacion() {
                const btnAnt = document.getElementById('btnPasoAnterior');
                const btnSig = document.getElementById('btnPasoSiguiente');
                if (!btnAnt || !btnSig) return;

                const idx = obtenerIndiceActivo();
                btnAnt.disabled = idx <= 0;
                btnSig.disabled = idx >= PASOS.length - 1;
            }

            window.navegarPaso = function(direccion) {
                const idx = obtenerIndiceActivo();
                const nuevoIdx = idx + direccion;
                if (nuevoIdx < 0 || nuevoIdx >= PASOS.length) return;

                if (typeof window.cambiarPaso === 'function') {
                    window.cambiarPaso(PASOS[nuevoIdx]);
                }
                actualizarBotonesNavegacion();
            };

            document.addEventListener('DOMContentLoaded', function() {
                actualizarBotonesNavegacion();

                const observer = new MutationObserver(actualizarBotonesNavegacion);
                document.querySelectorAll('.step-panel').forEach(function(panel) {
                    observer.observe(panel, {
                        attributes: true,
                        attributeFilter: ['class']
                    });
                });
            });

            window.addEventListener('load', actualizarBotonesNavegacion);
        })();
    </script>
</body>

</html>