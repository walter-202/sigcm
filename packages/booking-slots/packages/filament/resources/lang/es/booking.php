<?php

declare(strict_types=1);

return [
    'slot_picker' => [
        'label' => 'Horario',
        'date' => 'Fecha',
        'empty' => 'No hay horarios para la fecha elegida.',
        'choose_date' => 'Elige la fecha para ver los horarios.',
        'choose_resource' => 'Elige primero el profesional o servicio.',
        'full' => 'ocupado',
        'past' => 'pasado',
        'selected' => 'elegido',
        'invalid' => 'El horario elegido no es válido.',
        'not_available' => 'El horario elegido ya no está disponible.',
        'suggestions' => 'Próximos horarios libres',
        'timezone' => 'Hora de :timezone',
    ],

    'resources' => [
        'schedule' => [
            'label' => 'Horario',
            'plural' => 'Horarios',
            'navigation' => 'Horarios',
        ],
        'exception' => [
            'label' => 'Feriado o excepción',
            'plural' => 'Feriados y excepciones',
            'navigation' => 'Feriados y excepciones',
        ],
        'service_duration' => [
            'label' => 'Duración por servicio',
            'plural' => 'Duraciones por servicio',
            'navigation' => 'Duraciones por servicio',
        ],
        'navigation_group' => 'Agenda',
    ],

    'sections' => [
        'schedule' => 'Horario semanal',
        'exception' => 'Excepción',
        'scope' => 'Ámbito',
        'validity' => 'Vigencia',
    ],

    'fields' => [
        'resource' => 'Recurso',
        'resource_type' => 'Tipo de recurso',
        'scope' => 'Sede o ámbito',
        'scope_type' => 'Tipo de ámbito',
        'scope_any' => 'Sin ámbito (todas las sedes)',
        'scope_level' => 'Alcance',
        'service_type' => 'Tipo de servicio',
        'service' => 'Servicio',
        'minutes' => 'Minutos',
        'day_of_week' => 'Día',
        'start_time' => 'Desde',
        'end_time' => 'Hasta',
        'slot_minutes' => 'Duración del slot (min)',
        'capacity' => 'Capacidad por slot',
        'valid_from' => 'Vigente desde',
        'valid_until' => 'Vigente hasta',
        'kind' => 'Tipo',
        'starts_on' => 'Desde el día',
        'ends_on' => 'Hasta el día',
        'starts_at' => 'Hora de inicio',
        'ends_at' => 'Hora de fin',
        'reason' => 'Motivo',
        'service' => 'Servicio',
        'minutes' => 'Minutos',
    ],

    'days' => [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo',
    ],

    'scope_levels' => [
        'global' => 'Global (todo el sistema)',
        'scope' => 'Por sede o ámbito',
        'resource' => 'Por recurso',
    ],

    'kinds' => [
        'closed' => 'Cierre o feriado',
        'extra_opening' => 'Atención extra',
    ],

    'table' => [
        'empty' => 'Sin registros',
        'active' => 'Activo',
        'date_range' => ':from a :to',
    ],

    'install' => [
        'publish_config' => 'Publicar configuración',
        'publish_migrations' => 'Publicar migraciones',
        'run_migrations' => '¿Ejecutar las migraciones ahora?',
        'intro' => 'Instalando el plugin de agenda booking-slots…',
        'adapters' => 'Enlaza en tu aplicación los contratos que falten:',
        'next_steps' => 'Registra el plugin en el panel y publica tus propios adaptadores (ver README).',
        'done' => 'Listo.',
    ],
];
