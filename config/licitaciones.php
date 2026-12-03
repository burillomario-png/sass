<?php

return [
    'placsp' => [
        // Feed Atom de licitaciones publicadas en perfiles de contratante alojados en la PLACSP.
        'perfiles_url' => env(
            'PLACSP_PERFILES_URL',
            'https://contrataciondelsectorpublico.gob.es/sindicacion/sindicacion_643/licitacionesPerfilesContratanteCompleto3.atom'
        ),
        // Hosts a los que se permite seguir los enlaces "next" del feed.
        'hosts_permitidos' => ['contrataciondelsectorpublico.gob.es', 'contrataciondelestado.es'],
        'timeout' => (int) env('PLACSP_TIMEOUT', 60),
        'reintentos' => (int) env('PLACSP_REINTENTOS', 3),
    ],

    'zona_horaria' => 'Europe/Madrid',
    'hora' => env('LICITACIONES_HORA', '07:00'),
    'solape_dias' => (int) env('LICITACIONES_SOLAPE_DIAS', 3),
    'dias_iniciales' => (int) env('LICITACIONES_DIAS_INICIALES', 3),
    'max_paginas' => (int) env('LICITACIONES_MAX_PAGINAS', 200),

    'alertas_email' => env('ALERTAS_EMAIL'),
];
