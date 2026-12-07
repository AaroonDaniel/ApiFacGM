<?php

namespace App\Services\Siat\Sectores;

use App\Models\Factura;

class SectorRegistry
{
    /**
     * Devuelve el mapa [codigoSector => ClaseStrategy] desde config/siat.php.
     */
    public static function mapa(): array
    {
        $configurados = config('siat.sectores');

        if (is_array($configurados) && !empty($configurados)) {
            return $configurados;
        }

        return [
            Factura::SECTOR_COMPRA_VENTA => CompraVentaSector::class,
            Factura::SECTOR_HOTELES      => HotelesSector::class,
        ];
    }

    public static function estaRegistrado(int $codigoSector): bool
    {
        return isset(self::mapa()[$codigoSector]);
    }

    /**
     * Resuelve la estrategia del sector solicitado; si aún no tiene clase propia,
     * cae de forma segura a CompraVentaSector.
     */
    public static function resolver(int $codigoSector): SectorStrategyInterface
    {
        $mapa  = self::mapa();
        $clase = $mapa[$codigoSector] ?? CompraVentaSector::class;

        return new $clase();
    }
}