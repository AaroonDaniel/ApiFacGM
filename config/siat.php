<?php

use App\Models\Emisor;

return [

    'ambiente_urls' => [
        Emisor::AMBIENTE_PRODUCCION => env('SIAT_URL_PRODUCCION', 'https://siatrest.impuestos.gob.bo/v2/'),
        Emisor::AMBIENTE_PILOTO     => env('SIAT_URL_PILOTO', 'https://pilotosiatservicios.impuestos.gob.bo/v2/'),
    ],

    'qr_urls' => [
        Emisor::AMBIENTE_PRODUCCION => env('SIAT_QR_URL_PRODUCCION', 'https://siat.impuestos.gob.bo/consulta/QR'),
        Emisor::AMBIENTE_PILOTO     => env('SIAT_QR_URL_PILOTO', 'https://pilotosiatservicios.impuestos.gob.bo/consulta/QR'),
    ],

    'timeout' => env('SIAT_TIMEOUT', 10),

    'verify_ssl' => env('SIAT_VERIFY_SSL', true),

    'wsdl_cache_dir' => storage_path('app/siat/wsdl'),
    'wsdl_cache_ttl' => env('SIAT_WSDL_CACHE_TTL', 3600),

    'leyenda_defecto' => env(
        'SIAT_LEYENDA_DEFECTO',
        'Ley N° 453: El proveedor deberá entregar el producto en las modalidades y términos ofertados.'
    ),

    'admin_email' => env('SIAT_ADMIN_EMAIL'),

    'servicios_por_sector' => [
        1  => 'ServicioFacturacionCompraVenta',
        13 => 'ServicioFacturacionServicioBasico',
        15 => 'ServicioFacturacionEntidadFinanciera',
        22 => 'ServicioFacturacionTelecomunicaciones',
    ],

    'sectores' => [
        1  => \App\Services\Siat\Sectores\CompraVentaSector::class,
        16 => \App\Services\Siat\Sectores\HotelesSector::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Acceso al Panel de Configuración (/panel)
    |--------------------------------------------------------------------------
    |
    | En producción/staging es obligatorio definir PANEL_USER y PANEL_PASSWORD;
    | si faltan, el middleware devuelve 503 (fail-closed) en vez de dejar el
    | panel expuesto.
    |
    */
    'panel' => [
        'user'     => env('PANEL_USER'),
        'password' => env('PANEL_PASSWORD'),
    ],

];