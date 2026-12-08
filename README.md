# ApiFacGM — Pasarela de Facturación Electrónica SIAT (Bolivia)

API REST en Laravel para emisión, anulación, verificación, contingencia offline y transcripción CAFC ante el SIAT del Servicio de Impuestos Nacionales (SIN), con arquitectura multi-emisor, multi-punto de venta y multi-sector (Compra-Venta y Hoteles).

## Requisitos

- PHP 8.2+ con extensiones `soap`, `curl`, `mbstring`, `openssl`, `pdo_pgsql`, `zlib`
- Composer y PostgreSQL 14+
- Queue worker (`queue:work`) y Scheduler (`schedule:run`) activos en producción

## Instalación rápida

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate