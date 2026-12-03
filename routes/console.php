<?php

use Illuminate\Support\Facades\Schedule;

// El cron del servidor ejecuta `php artisan schedule:run` cada minuto;
// Laravel decide aquí cuándo toca lanzar la sincronización diaria.
Schedule::command('licitaciones:sincronizar')
    ->dailyAt(config('licitaciones.hora'))
    ->timezone(config('licitaciones.zona_horaria'))
    ->withoutOverlapping(120)
    ->appendOutputTo(storage_path('logs/sincronizacion.log'));
