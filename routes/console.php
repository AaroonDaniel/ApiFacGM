<?php

use Illuminate\Support\Facades\Schedule;

$tz = 'America/La_Paz';

// Reconciliación/validación de contingencias offline cada 5 minutos.
Schedule::command('siat:procesar-contingencias')
    ->everyFiveMinutes()
    ->timezone($tz)
    ->withoutOverlapping(10);

// Renovación proactiva del CUFD (vigencia ~24h) cada hora.
Schedule::command('siat:renovar-cufd')
    ->hourly()
    ->timezone($tz)
    ->withoutOverlapping(30);

// Alerta de plazos de envío de contingencias (48h offline / 72h CAFC).
Schedule::command('siat:alertar-plazos')
    ->hourly()
    ->timezone($tz)
    ->withoutOverlapping(30);

// Sincronización diaria de catálogos paramétricos contra el SIAT.
Schedule::command('siat:sincronizar-catalogos')
    ->dailyAt('03:00')
    ->timezone($tz)
    ->withoutOverlapping(60);

// Alarma y renovación proactiva del CUIS (vigencia ~365 días).
Schedule::command('siat:renovar-cuis')
    ->dailyAt('03:30')
    ->timezone($tz)
    ->withoutOverlapping(60);