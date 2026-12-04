<?php

use App\Models\Emisor;

return [

    /*
    |--------------------------------------------------------------------------
    | URLs base del SIAT por ambiente
    |--------------------------------------------------------------------------
    |
    | Indexado por Emisor::AMBIENTE_PRODUCCION (1) y Emisor::AMBIENTE_PILOTO (2).
    | Cada emisor trae su propio 'emiamb'; SiatService elige la URL según eso.
    |
    */
    'ambiente_urls' => [
        Emisor::AMBIENTE_PRODUCCION => env('SIAT_URL_PRODUCCION', 'https://siatrest.impuestos.gob.bo/v2/'),
        Emisor::AMBIENTE_PILOTO     => env('SIAT_URL_PILOTO', 'https://pilotosiatservicios.impuestos.gob.bo/v2/'),
    ],

    /*
    |--------------------------------------------------------------------------
    | URLs del validador de QR por ambiente
    |--------------------------------------------------------------------------
    |
    | Dominio distinto al de los servicios SOAP (ambiente_urls): este es el
    | validador público que la app "SIAT en tus manos" y cualquier lector de
    | cámara abren al escanear el QR de la representación gráfica.
    |
    */
    'qr_urls' => [
        Emisor::AMBIENTE_PRODUCCION => env('SIAT_QR_URL_PRODUCCION', 'https://siat.impuestos.gob.bo/consulta/QR'),
        Emisor::AMBIENTE_PILOTO     => env('SIAT_QR_URL_PILOTO', 'https://pilotosiat.impuestos.gob.bo/consulta/QR'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Timeout de conexión (segundos)
    |--------------------------------------------------------------------------
    */
    'timeout' => env('SIAT_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Verificación SSL
    |--------------------------------------------------------------------------
    |
    | Desactivar solo en desarrollo si el WSDL del piloto da problemas de
    | certificado. En producción debe quedar en true.
    |
    */
    'verify_ssl' => env('SIAT_VERIFY_SSL', true),

    /*
    |--------------------------------------------------------------------------
    | Caché de WSDL
    |--------------------------------------------------------------------------
    */
    'wsdl_cache_dir' => storage_path('app/siat/wsdl'),
    'wsdl_cache_ttl' => env('SIAT_WSDL_CACHE_TTL', 3600),

    /*
    |--------------------------------------------------------------------------
    | Leyenda por defecto para el XML
    |--------------------------------------------------------------------------
    */
    'leyenda_defecto' => env(
        'SIAT_LEYENDA_DEFECTO',
        'Ley N° 453: El proveedor deberá entregar el producto en las modalidades y términos ofertados.'
    ),

    /*
    |--------------------------------------------------------------------------
    | Correo del administrador para alertas de contingencia
    |--------------------------------------------------------------------------
    |
    | Destino de las alertas de urgencia cuando un evento significativo
    | supera el plazo normativo para terminar de enviar su paquete offline
    | (48h) o su paquete CAFC (72h) — ver comando siat:alertar-plazos.
    |
    */
    'admin_email' => env('SIAT_ADMIN_EMAIL'),

    /*
    |--------------------------------------------------------------------------
    | Servicio SOAP de facturación por código de documento sector
    |--------------------------------------------------------------------------
    |
    | Si un sector no aparece aquí (ej. 16 = Hoteles), SiatService resuelve
    | automáticamente ServicioFacturacionElectronica (modalidad 1) o
    | ServicioFacturacionComputarizada (modalidad 2).
    |
    */
    'servicios_por_sector' => [
        1  => 'ServicioFacturacionCompraVenta',
        13 => 'ServicioFacturacionServicioBasico',
        15 => 'ServicioFacturacionEntidadFinanciera',
        22 => 'ServicioFacturacionTelecomunicaciones',
    ],

];
