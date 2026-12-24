<?php

return [
    'nav' => 'Sedes',
    'singular' => 'Sede',
    'title' => 'Sedes de la clínica',
    'section' => 'Datos de la sede',
    'fields' => [
        'name' => 'Nombre',
        'code' => 'Código',
        'address' => 'Dirección',
        'phone' => 'Teléfono',
        'timezone' => 'Zona horaria',
        'is_active' => 'Sede activa',
        'users' => 'Usuarios asignados',
        'doctors' => 'Médicos que atienden aquí',
        'appointments' => 'Citas',
    ],
    'selector' => [
        'label' => 'Sede',
        'all' => 'Todas las sedes',
    ],
    'errors' => [
        'site_required' => 'Elige una sede antes de agendar la cita.',
        'doctor_not_in_site' => 'El médico seleccionado no atiende en esta sede.',
        'site_not_allowed' => 'No tienes acceso a esa sede.',
        'appointment_other_site' => 'La cita pertenece a otra sede.',
    ],
    'saved' => 'Sede guardada correctamente.',

    'dashboard' => [
        'audit_events_by_site' => 'Eventos de citas de la sede',
        'audit_events_by_site_desc' => 'Eventos auditados de las citas de la sede actual',
    ],
];
