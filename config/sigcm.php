<?php

return [
    'break_glass_minutes' => (int) env('SIGCM_BREAK_GLASS_MINUTES', 60),

    'appointments' => [
        /*
        | Duración estándar del bloque de atención, en minutos. La agenda por slots
        | completa queda para el issue #17; aquí solo se usa como valor por defecto
        | al calcular la hora de fin de una cita nueva.
        */
        'slot_minutes' => (int) env('SIGCM_APPOINTMENT_SLOT_MINUTES', 30),

        /*
        | Minutos de tolerancia después de `ends_at` antes de considerar vencida una
        | cita que sigue activa. Decisión de Walter para SIGCM: 60 minutos.
        | Sobrescribible con SIGCM_APPOINTMENT_EXPIRY_GRACE_MINUTES.
        */
        'expiry_grace_minutes' => (int) env('SIGCM_APPOINTMENT_EXPIRY_GRACE_MINUTES', 60),

        /*
        | Horario de atención POR DEFECTO. El horario real se administra desde
        | la pantalla «Horario de atención» (permiso Shield View:HorarioAtencionPage)
        | y se guarda en `clinic_settings`; estos valores solo aplican mientras no
        | exista configuración guardada. `days` usa ISO-8601 (1 = lunes).
        */
        'business_hours' => [
            'days' => [1, 2, 3, 4, 5, 6],
            'opens_at' => '07:00',
            'closes_at' => '20:00',
        ],

        /*
        | Permite agendar en fechas pasadas. Se usa solo para cargas históricas
        | explícitas (importaciones autorizadas); por defecto está deshabilitado.
        */
        'allow_past_scheduling' => (bool) env('SIGCM_ALLOW_PAST_SCHEDULING', false),
    ],
];
