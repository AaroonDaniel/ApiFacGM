<?php

namespace App\Http\Controllers;

use App\Models\Emisor;
use App\Models\PuntoVenta;
use App\Models\Secuencia;
use App\Models\SiatCodigo;
use App\Models\SistemaCliente;
use App\Services\SiatService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class PanelConfiguracionController extends Controller
{
    public function index(): View
    {
        abort_unless(app()->environment('local'), 404);

        $sistemas = SistemaCliente::orderBy('sisid', 'desc')->get();
        $emisores = Emisor::with([
            'sistema',
            'puntosVenta' => fn ($q) => $q->orderBy('pvsuc')->orderBy('pvpdv'),
        ])->orderBy('emiid', 'desc')->get();

        $ambientesPorEmisor = $emisores->pluck('emiamb', 'emiid');
        $codigosPorCaja = [];
        $secuenciasPorCaja = [];

        $codigosActivos = SiatCodigo::where('scoest', true)
            ->where('scoven', '>', now())
            ->orderByDesc('scoid')
            ->get();

        foreach ($codigosActivos as $codigo) {
            $ambEmisor = $ambientesPorEmisor[$codigo->emiid] ?? null;
            if ($ambEmisor !== null && (int) $codigo->scoamb !== (int) $ambEmisor) {
                continue;
            }

            $clave = (int) $codigo->emiid . ':' . (int) $codigo->scosuc . ':' . (int) $codigo->scopdv;
            $tipo  = strtoupper(trim((string) $codigo->scotipo));

            if ($tipo === 'CUIS' && !isset($codigosPorCaja[$clave]['cuis'])) {
                $codigosPorCaja[$clave]['cuis'] = $codigo;
            } elseif ($tipo === 'CUFD' && !isset($codigosPorCaja[$clave]['cufd'])) {
                $codigosPorCaja[$clave]['cufd'] = $codigo;
            }
        }

        $secuencias = Secuencia::orderBy('sectipodoc')->get();
        foreach ($secuencias as $sec) {
            $clave = (int) $sec->emiid . ':' . (int) $sec->secsuc . ':' . (int) $sec->secpdv;
            $secuenciasPorCaja[$clave][(int) $sec->sectipodoc] = (int) $sec->secultimo;
        }

        return view('panel.configuracion', compact(
            'sistemas',
            'emisores',
            'codigosPorCaja',
            'secuenciasPorCaja'
        ));
    }

    public function storeSistema(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos = $request->validate([
            'sisnom' => 'required|string|max:150',
            'siscod' => 'nullable|string|max:50',
        ]);

        $nombre = trim($datos['sisnom']);
        $codigoManual = trim((string) ($datos['siscod'] ?? ''));

        if ($codigoManual !== '') {
            $codigoNormalizado = Str::upper(Str::slug($codigoManual, '_'));
            if ($codigoNormalizado === '') {
                return redirect()
                    ->route('panel.index')
                    ->with('active_tab', 'paso-1')
                    ->withInput()
                    ->withErrors(['siscod' => 'El identificador interno debe contener letras o números válidos.']);
            }

            if (SistemaCliente::where('siscod', $codigoNormalizado)->exists()) {
                return redirect()
                    ->route('panel.index')
                    ->with('active_tab', 'paso-1')
                    ->withInput()
                    ->withErrors(['siscod' => "Ya existe un sistema con el identificador '{$codigoNormalizado}'."]);
            }
        } else {
            $codigoNormalizado = $this->generarIdentificadorUnico($nombre);
        }

        $plainKey = Str::random(64);

        SistemaCliente::create([
            'siscod'    => $codigoNormalizado,
            'sisnom'    => $nombre,
            'sisapikey' => $plainKey,
            'sisest'    => true,
        ]);

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-1')
            ->with('success', "Sistema '{$nombre}' creado correctamente (identificador: {$codigoNormalizado}).")
            ->with('generated_apikey', $plainKey);
    }

    public function storeEmisor(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos = $request->validate([
            'sisid'          => 'nullable|integer|exists:sistemas_cliente,sisid',
            'eminit'         => 'required|string|max:20',
            'emirazsoc'      => 'required|string|max:255',
            'emimun'         => 'required|string|max:100',
            'emidir'         => 'required|string|max:255',
            'emitel'         => 'nullable|string|max:30',
            'emisis'         => 'required|string|max:50',
            'emisuc'         => 'required|integer|min:0',
            'emipdv'         => 'required|integer|min:0',
            'emitoken'       => 'required|string',
            'emimod'         => 'required|in:1,2',
            'emiamb'         => 'required|in:1,2',
            'secuencia_init' => 'nullable|integer|min:0',
        ]);

        $suc = (int) $datos['emisuc'];
        $pdv = (int) $datos['emipdv'];
        $secuenciaInit = (int) ($datos['secuencia_init'] ?? 0);

        $emisor = DB::transaction(function () use ($datos, $suc, $pdv, $secuenciaInit) {
            $emisor = Emisor::updateOrCreate(
                ['eminit' => trim($datos['eminit'])],
                [
                    'sisid'     => $datos['sisid'] ?: null,
                    'emirazsoc' => trim($datos['emirazsoc']),
                    'emimun'    => trim($datos['emimun']),
                    'emidir'    => trim($datos['emidir']),
                    'emitel'    => !empty($datos['emitel']) ? trim($datos['emitel']) : null,
                    'emisis'    => trim($datos['emisis']),
                    'emisuc'    => $suc,
                    'emipdv'    => $pdv,
                    'emitoken'  => trim($datos['emitoken']),
                    'emimod'    => (int) $datos['emimod'],
                    'emiamb'    => (int) $datos['emiamb'],
                    'emiest'    => true,
                ]
            );

            PuntoVenta::firstOrCreate(
                ['emiid' => $emisor->emiid, 'pvsuc' => $suc, 'pvpdv' => $pdv],
                ['pvest' => true]
            );

            Secuencia::firstOrCreate(
                ['emiid' => $emisor->emiid, 'secsuc' => $suc, 'secpdv' => $pdv, 'sectipodoc' => 1],
                ['secultimo' => $secuenciaInit]
            );

            return $emisor;
        });

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-3')
            ->with('selected_caja', ['emiid' => $emisor->emiid, 'sucursal' => $suc, 'pdv' => $pdv])
            ->with('success', "Emisor '{$emisor->emirazsoc}' (NIT {$emisor->eminit}) guardado con su caja principal (Sucursal {$suc}, Caja {$pdv}).");
    }

    public function storePuntoVenta(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos = $request->validate([
            'emiid'     => 'required|integer|exists:emisores,emiid',
            'pvsuc'     => 'required|integer|min:0',
            'pvpdv'     => 'required|integer|min:0',
            'secultimo' => 'required|integer|min:0',
        ]);

        $emisor = Emisor::findOrFail($datos['emiid']);
        $suc = (int) $datos['pvsuc'];
        $pdv = (int) $datos['pvpdv'];
        $secInicial = (int) $datos['secultimo'];

        $existente = PuntoVenta::where('emiid', $emisor->emiid)
            ->where('pvsuc', $suc)
            ->where('pvpdv', $pdv)
            ->first();

        if ($existente) {
            if (!$existente->pvest) {
                $existente->update(['pvest' => true]);
            }

            $secuencia = Secuencia::firstOrCreate(
                ['emiid' => $emisor->emiid, 'secsuc' => $suc, 'secpdv' => $pdv, 'sectipodoc' => 1],
                ['secultimo' => $secInicial]
            );

            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-3')
                ->with('selected_caja', ['emiid' => $emisor->emiid, 'sucursal' => $suc, 'pdv' => $pdv])
                ->with('info', "La Sucursal {$suc} / Caja {$pdv} ya existe para {$emisor->emirazsoc} (último correlativo #{$secuencia->secultimo}). Se seleccionó para usarla directamente sin sobrescribirla.");
        }

        DB::transaction(function () use ($emisor, $suc, $pdv, $secInicial) {
            PuntoVenta::create([
                'emiid' => $emisor->emiid,
                'pvsuc' => $suc,
                'pvpdv' => $pdv,
                'pvest' => true,
            ]);

            Secuencia::firstOrCreate(
                ['emiid' => $emisor->emiid, 'secsuc' => $suc, 'secpdv' => $pdv, 'sectipodoc' => 1],
                ['secultimo' => $secInicial]
            );
        });

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-3')
            ->with('selected_caja', ['emiid' => $emisor->emiid, 'sucursal' => $suc, 'pdv' => $pdv])
            ->with('success', "Sucursal {$suc} / Caja {$pdv} registrada para {$emisor->emirazsoc} iniciando desde la factura #" . ($secInicial + 1) . '.');
    }

    public function vincularSistema(Request $request, Emisor $emisor): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos =$request->validate([
            'sisid' => 'nullable|integer|exists:sistemas_cliente,sisid',
        ]);

        $emisor->update(['sisid' =>$datos['sisid'] ?: null]);

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-estado')
            ->with('success', "Vinculación de {$emisor->emirazsoc} (NIT {$emisor->eminit}) actualizada.");
    }

    public function gestionarCuis(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos =$request->validate([
            'emiid'       => 'required|integer|exists:emisores,emiid',
            'sucursal'    => 'required|integer|min:0',
            'pdv'         => 'required|integer|min:0',
            'modo'        => 'required|in:manual,siat',
            'cuis_manual' => 'required_if:modo,manual|nullable|string|max:50',
            'vencimiento' => 'nullable|string|max:60',
        ]);

        $emisor = Emisor::findOrFail($datos['emiid']);
        $suc = (int)$datos['sucursal'];
        $pdv = (int)$datos['pdv'];
        $cajaSeleccionada = ['emiid' =>$emisor->emiid, 'sucursal' => $suc, 'pdv' =>$pdv];

        // Asegura que la caja exista localmente sin sobrescribir secuencias previas.
        PuntoVenta::firstOrCreate(
            ['emiid' => $emisor->emiid, 'pvsuc' => $suc, 'pvpdv' =>$pdv],
            ['pvest' => true]
        );
        Secuencia::firstOrCreate(
            ['emiid' => $emisor->emiid, 'secsuc' => $suc, 'secpdv' =>$pdv, 'sectipodoc' => 1],
            ['secultimo' => 0]
        );

        try {
            if ($datos['modo'] === 'manual') {
                $cuisValor = strtoupper(trim((string)$datos['cuis_manual']));
                $vencimiento = !empty(trim((string) ($datos['vencimiento'] ?? '')))
                    ? Carbon::parse(trim((string) $datos['vencimiento']))
                    : now()->addYear();

                $this->persistirCuis($emisor,$suc, $pdv,$cuisValor, $vencimiento);$origenTexto = "CUIS manual '{$cuisValor}' registrado";
            } else {
                $siat = new SiatService($emisor, $suc,$pdv);
                $res =$siat->getCuis(true);

                if (!($res['success'] ?? false) || empty($res['codigo'])) {$detalle = $res['mensaje'] ?? $res['error'] ?? 'El SIAT no devolvió un CUIS.';
                    return redirect()
                        ->route('panel.index')
                        ->with('active_tab', 'paso-4')
                        ->with('selected_caja', $cajaSeleccionada)
                        ->withErrors(['siat' => "No se pudo obtener el CUIS desde SIAT ({$detalle}). Puedes ingresarlo manualmente si ya lo tienes del portal."]);
                }

                $cuisValor = strtoupper(trim((string)$res['codigo']));
                $vencimiento = !empty($res['fechaVigencia'])
                    ? Carbon::parse($res['fechaVigencia'])
                    : now()->addMonths(11);

                $this->persistirCuis($emisor, $suc,$pdv, $cuisValor,$vencimiento);
                $origenTexto = "CUIS '{$cuisValor}' obtenido desde SIAT";
            }
        } catch (Throwable $e) {
            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->with('selected_caja', $cajaSeleccionada)
                ->withErrors(['siat' => 'Error al registrar u obtener el CUIS: ' . $e->getMessage()]);
        }

        // Generar CUFD automáticamente inmediatamente después de registrar el CUIS.
        try {
            $siat = new SiatService($emisor, $suc,$pdv);
            $cufd =$siat->getActiveCufd();

            if ($cufd) {
                return redirect()
                    ->route('panel.index')
                    ->with('active_tab', 'paso-4')
                    ->with('selected_caja', $cajaSeleccionada)
                    ->with('success', "{$origenTexto} (Sucursal {$suc}, Caja {$pdv}) y CUFD generado automáticamente vigente hasta " . $cufd->scoven->format('d/m/Y H:i') . '.');
            }

            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->with('selected_caja', $cajaSeleccionada)
                ->with('success', "{$origenTexto} para Sucursal {$suc} / Caja {$pdv} (vigente hasta {$vencimiento->format('d/m/Y')}).")
                ->with('warning', 'El CUIS quedó guardado, pero no se pudo generar el CUFD automáticamente ahora. Revisa la conexión o el token delegado e inténtalo en el bloque de renovación manual (también se genera solo al emitir una factura).');
        } catch (Throwable $e) {
            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->with('selected_caja', $cajaSeleccionada)
                ->with('success', "{$origenTexto} para Sucursal {$suc} / Caja {$pdv}.")
                ->with('warning', 'El CUIS quedó guardado, pero falló la generación automática del CUFD: ' . $e->getMessage());
        }
    }

    public function generarCufd(Request $request): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos =$request->validate([
            'emiid'    => 'required|integer|exists:emisores,emiid',
            'sucursal' => 'required|integer|min:0',
            'pdv'      => 'required|integer|min:0',
        ]);

        $emisor = Emisor::findOrFail($datos['emiid']);
        $suc = (int)$datos['sucursal'];
        $pdv = (int)$datos['pdv'];
        $cajaSeleccionada = ['emiid' =>$emisor->emiid, 'sucursal' => $suc, 'pdv' =>$pdv];

        try {
            $siat = new SiatService($emisor, $suc,$pdv);
            $cufd =$siat->getActiveCufd();

            if (!$cufd) {
                return redirect()
                    ->route('panel.index')
                    ->with('active_tab', 'paso-4')
                    ->with('selected_caja', $cajaSeleccionada)
                    ->withErrors(['siat' => 'No se pudo generar el CUFD. Verifica que esta Sucursal / Caja tenga primero un CUIS vigente.']);
            }

            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->with('selected_caja', $cajaSeleccionada)
                ->with('success', "CUFD vigente listo para NIT {$emisor->eminit} (Sucursal {$suc}, Caja {$pdv}) hasta " . $cufd->scoven->format('d/m/Y H:i') . '.');
        } catch (Throwable $e) {
            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->with('selected_caja', $cajaSeleccionada)
                ->withErrors(['siat' => 'Error al generar CUFD: ' . $e->getMessage()]);
        }
    }

    public function sincronizarCatalogos(): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        try {
            Artisan::call('siat:sincronizar-catalogos');
            $salida = trim(Artisan::output());

            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->with('success', 'Sincronización de catálogos y hora oficial del SIN completada.')
                ->with('artisan_output', $salida);
        } catch (Throwable $e) {
            return redirect()
                ->route('panel.index')
                ->with('active_tab', 'paso-4')
                ->withErrors(['siat' => 'Error al sincronizar catálogos: ' . $e->getMessage()]);
        }
    }

    public function regenerarApiKey(SistemaCliente $sistema): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $plainKey = Str::random(64);

        $sistema->update([
            'sisapikey' => $plainKey,
            'sisest'    => true,
        ]);

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-1')
            ->with('success', "Nueva API Key generada para '{$sistema->sisnom}'.")
            ->with('generated_apikey', $plainKey);
    }

    public function updateSistema(Request $request, SistemaCliente$sistema): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $datos =$request->validate([
            'siscod' => 'required|string|max:50|unique:sistemas_cliente,siscod,' . $sistema->sisid . ',sisid',
            'sisnom' => 'required|string|max:150',
            'sisest' => 'nullable|boolean',
        ]);

        $sistema->update([
            'siscod' => Str::upper(Str::slug(trim($datos['siscod']), '_')),
            'sisnom' => trim($datos['sisnom']),
            'sisest' => $request->boolean('sisest', true),
        ]);

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-1')
            ->with('success', "Sistema '{$sistema->sisnom}' actualizado correctamente.");
    }

    public function destroySistema(SistemaCliente $sistema): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $nombre =$sistema->sisnom;
        $sistema->delete();

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-1')
            ->with('success', "Sistema '{$nombre}' eliminado.");
    }

    public function toggleEstadoSistema(SistemaCliente $sistema): RedirectResponse
    {
        abort_unless(app()->environment('local'), 404);

        $sistema->update([
            'sisest' => !$sistema->sisest,
        ]);

        $estadoTexto =$sistema->sisest ? 'activado' : 'inactivado';

        return redirect()
            ->route('panel.index')
            ->with('active_tab', 'paso-1')
            ->with('success', "Sistema '{$sistema->sisnom}' {$estadoTexto} correctamente.");
    }

    private function persistirCuis(Emisor $emisor, int $suc, int $pdv, string $cuisValor, Carbon $vencimiento): void
    {
        DB::transaction(function () use ($emisor, $suc, $pdv, $cuisValor, $vencimiento) {
            Emisor::whereKey($emisor->emiid)->lockForUpdate()->first();

            SiatCodigo::where('emiid', $emisor->emiid)
                ->whereIn('scotipo', array_unique([SiatCodigo::TIPO_CUIS, 'CUIS', 'cuis']))
                ->where('scoamb', $emisor->emiamb)
                ->where('scosuc', $suc)
                ->where('scopdv', $pdv)
                ->where('scoest', true)
                ->update(['scoest' => false]);

            SiatCodigo::create([
                'emiid'      => $emisor->emiid,
                'scotipo'    => SiatCodigo::TIPO_CUIS,
                'scovalor'   => $cuisValor,
                'scocodctrl' => null,
                'scoamb'     => $emisor->emiamb,
                'scosuc'     => $suc,
                'scopdv'     => $pdv,
                'scoemi'     => now(),
                'scoven'     => $vencimiento,
                'scoest'     => true,
            ]);
        });
    }

    private function generarIdentificadorUnico(string $nombre): string
    {
        $base = Str::upper(Str::slug($nombre, '_'));$base = substr($base !== '' ?$base : 'SISTEMA', 0, 44);

        $candidato =$base;
        $sufijo = 2;

        while (SistemaCliente::where('siscod', $candidato)->exists()) {$candidato = substr($base, 0, 44) . '_' .$sufijo;
            $sufijo++;
        }

        return $candidato;
    }
}