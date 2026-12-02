<?php

namespace App\Jobs;

use App\Models\Actividad;
use App\Models\Emisor;
use App\Models\Leyenda;
use App\Models\MetodoPago;
use App\Models\Moneda;
use App\Models\MotivoAnulacion;
use App\Models\MotivoEventoSignificativo;
use App\Models\ProductoServicio;
use App\Models\TipoDocumentoIdentidad;
use App\Models\TipoDocumentoSector;
use App\Models\UnidadMedida;
use App\Services\SiatService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SincronizarCatalogosSiatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(
        public ?int $emisorId = null,
    ) {}

    public function middleware(): array
    {
        $key = $this->emisorId
            ? "siat-catalogos-emisor-{$this->emisorId}"
            : 'siat-catalogos-global';

        return [(new WithoutOverlapping($key))->expireAfter(180)];
    }

    public function backoff(): array
    {
        return [5, 15, 45];
    }

    public function handle(): void
    {
        $emisores = $this->emisorId
            ? Emisor::where('emiid', $this->emisorId)->where('emiest', true)->get()
            : Emisor::where('emiest', true)->get();

        if ($emisores->isEmpty()) {
            Log::warning('SincronizarCatalogosSiatJob: sin emisores activos.');
            return;
        }

        foreach ($emisores as $emisor) {
            $this->sincronizarPorEmisor($emisor);
        }

        $siat = new SiatService($emisores->first());
        $this->sincronizarGlobales($siat);
        $this->verificarDeriva($siat);
    }

    private function sincronizarPorEmisor(Emisor $emisor): void
    {
        $siat = new SiatService($emisor);

        $actividades = $siat->sincronizarActividades();
        if ($actividades['success'] ?? false) {
            DB::transaction(function () use ($emisor, $actividades) {
                Actividad::where('emiid', $emisor->emiid)->delete();
                foreach (($actividades['items'] ?? []) as $item) {
                    Actividad::create([
                        'emiid'   => $emisor->emiid,
                        'actcod'  => $item->codigoCaeb,
                        'actdesc' => $item->descripcion,
                        'actest'  => true,
                    ]);
                }
            });
        }

        $productos = $siat->sincronizarProductosServicios();
        if ($productos['success'] ?? false) {
            DB::transaction(function () use ($emisor, $productos) {
                ProductoServicio::where('emiid', $emisor->emiid)->delete();
                foreach (($productos['items'] ?? []) as $item) {
                    ProductoServicio::create([
                        'emiid'     => $emisor->emiid,
                        'proactcod' => $item->codigoActividad,
                        'procodsin' => (string) $item->codigoProducto,
                        'prodesc'   => $item->descripcionProducto,
                    ]);
                }
            });
        }
    }

    private function sincronizarGlobales(SiatService $siat): void
    {
        $this->reemplazar($siat->sincronizarUnidadesMedida(), UnidadMedida::class, fn ($item) => [
            'unicod'  => (int) $item->codigoClasificador,
            'unidesc' => $item->descripcion,
        ]);

        $leyendas = $siat->sincronizarLeyendas();
        if ($leyendas['success'] ?? false) {
            $items = $leyendas['items'] ?? $leyendas['data'] ?? $leyendas['datos'] ?? [];
            DB::transaction(function () use ($items) {
                Leyenda::query()->delete();
                foreach ($items as $item) {
                    Leyenda::create([
                        'leyactcod' => $item->codigoActividad,
                        'leydesc'   => $item->descripcionLeyenda,
                    ]);
                }
            });
        }

        $this->reemplazar($siat->sincronizarTiposDocumentoIdentidad(), TipoDocumentoIdentidad::class, fn ($item) => [
            'tdicod'  => (int) $item->codigoClasificador,
            'tdidesc' => $item->descripcion,
        ]);

        $this->reemplazar($siat->sincronizarMetodosPago(), MetodoPago::class, fn ($item) => [
            'mpacod'  => (int) $item->codigoClasificador,
            'mpadesc' => $item->descripcion,
        ]);

        $this->reemplazar($siat->sincronizarMotivosAnulacion(), MotivoAnulacion::class, fn ($item) => [
            'moacod'  => (int) $item->codigoClasificador,
            'moadesc' => $item->descripcion,
        ]);

        $this->reemplazar($siat->sincronizarTiposMoneda(), Moneda::class, fn ($item) => [
            'moncod'  => (int) $item->codigoClasificador,
            'mondesc' => $item->descripcion,
        ]);

        $this->reemplazar($siat->sincronizarTiposDocumentoSector(), TipoDocumentoSector::class, fn ($item) => [
            'tdscod'  => (int) $item->codigoClasificador,
            'tdsdesc' => $item->descripcion,
        ]);

        $this->reemplazar($siat->sincronizarMotivosEventoSignificativo(), MotivoEventoSignificativo::class, fn ($item) => [
            'mevcod'  => (int) $item->codigoClasificador,
            'mevdesc' => $item->descripcion,
        ]);
    }

    private function reemplazar(array $resultado, string $modelClass, callable $mapper): void
    {
        if (!($resultado['success'] ?? false)) {
            return;
        }

        $registros = $resultado['items'] ?? $resultado['data'] ?? $resultado['datos'] ?? [];
        foreach ($registros as $item) {
            $data = $mapper($item);
            $pk = array_key_first($data);
            $modelClass::updateOrCreate([$pk => $data[$pk]], $data);
        }
    }

    private function verificarDeriva(SiatService $siat): void
    {
        $res = $siat->sincronizarFechaHora();
        if (($res['success'] ?? false) && abs((int) ($res['deriva_segundos'] ?? 0)) >= 60) {
            Log::critical("Deriva de reloj SIAT de {$res['deriva_segundos']}s.");
        }
    }
}