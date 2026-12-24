<?php

return [
    'nav' => [
        'cluster' => 'Configuración',
    ],

    'roles' => [
        'super_admin' => 'Super administrador',
        'medico' => 'Médico',
        'recepcion' => 'Recepción',
        'admin_sede' => 'Administrador de sede',
    ],

    'save' => 'Guardar ajustes',
    'saved' => 'Ajustes guardados.',
    'minutes' => ':minutes min',

    'agenda' => [
        'nav' => 'Agenda',
        'title' => 'Ajustes de agenda',
        'subtitle' => 'Duración de citas, tolerancias y horario de atención.',
        'section_rules' => 'Reglas de agenda',
        'section_hours' => 'Horario de atención',
        'section_hours_desc' => 'Activa cada día y agrega uno o varios tramos. Un día sin tramos queda cerrado y no admite citas.',
        'slot_minutes' => 'Duración por defecto (minutos)',
        'allowed_slot_minutes' => 'Duraciones permitidas',
        'expiry_grace_minutes' => 'Tolerancia de vencimiento (minutos)',
        'expiry_grace_minutes_help' => 'Minutos después del fin de la cita antes de marcarla como vencida.',
        'min_booking_lead_minutes' => 'Anticipación mínima para reservar (minutos)',
        'max_booking_lead_days' => 'Anticipación máxima para reservar (días)',
        'is_open' => 'Se atiende este día',
        'openings' => 'Tramos de atención',
        'opens_at' => 'Apertura',
        'closes_at' => 'Cierre',
        'add_range' => 'Agregar tramo',
    ],

    'security' => [
        'nav' => 'Seguridad y firma',
        'title' => 'Ajustes de seguridad',
        'subtitle' => 'MFA obligatorio y contraseña al firmar consultas.',
        'section' => 'Seguridad de las cuentas',
        'mfa_required_roles' => 'Roles con MFA obligatorio',
        'allow_mfa_deferral' => 'Permitir configurar el MFA más tarde',
        'allow_mfa_deferral_help' => 'Si está activo, los usuarios sin MFA pueden ingresar posponiendo el enlace durante esa sesión.',
        'defer_mfa_action' => 'Configurar más tarde',
        'defer_mfa_notice' => 'Configuración de MFA pospuesta por esta sesión. Puedes activarla luego desde tu perfil.',
        'require_password_on_sign' => 'Pedir contraseña al firmar una consulta',
        'signature_password_grace_minutes' => 'Ventana de gracia para firmar (minutos)',
    ],

    'notifications' => [
        'nav' => 'Avisos',
        'title' => 'Ajustes de avisos',
        'subtitle' => 'Canales y eventos que generan notificaciones.',
        'section_channels' => 'Canales',
        'section_channels_desc' => 'Correo y WhatsApp llegarán después de esta ola; por ahora solo se usa la campana del panel.',
        'section_events' => 'Eventos',
        'database_channel_enabled' => 'Notificaciones dentro del sistema',
        'mail_channel_enabled' => 'Correo electrónico',
        'whatsapp_channel_enabled' => 'WhatsApp',
        'notify_patient_checked_in' => 'Paciente en sala de espera (aviso al médico)',
        'notify_appointment_today_tomorrow_changed' => 'Citas de hoy o mañana creadas, reprogramadas o canceladas (aviso al médico)',
        'notify_appointment_expired' => 'Cita marcada como vencida (aviso al médico y recepción)',
        'notify_unsigned_draft_24h' => 'Borrador clínico sin firmar con más de 24 h (aviso al médico)',
        'notify_diagnostic_report_registered' => 'Informe diagnóstico registrado (aviso al médico solicitante)',
        'notify_appointment_confirmed' => 'Avisar cuando se confirma una cita',
        'notify_appointment_cancelled' => 'Avisar cuando se cancela una cita',
        'notify_consultation_signed' => 'Avisar cuando se firma una consulta',
    ],

    'brand' => [
        'nav' => 'Marca',
        'title' => 'Marca del panel',
        'subtitle' => 'Nombre, logo, favicon y color primario.',
        'section' => 'Identidad visual',
        'name' => 'Nombre del sistema',
        'logo_path' => 'Logo (ruta pública)',
        'favicon_path' => 'Favicon (ruta pública)',
        'path_help' => 'Ruta relativa a public/, por ejemplo img/logo.svg.',
        'primary_color' => 'Color primario',
        'primary_color_help' => 'Hexadecimal con seis dígitos, por ejemplo #0d9488.',
    ],

    'patients' => [
        'nav' => 'Pacientes',
        'title' => 'Ajustes de pacientes',
        'subtitle' => 'Documentos aceptados en el alta de pacientes.',
        'section' => 'Registro de pacientes',
        'document_types' => 'Tipos de documento permitidos',
        'passport' => 'Pasaporte',
        'foreign_id' => 'Carnet de extranjería',
        'require_document' => 'Exigir documento al dar de alta',
    ],

    'audit' => [
        'entity' => 'Ajustes del sistema',
        'operation' => 'UPDATE',
        'changed' => 'Se modificó :group',
        'previous' => 'anterior',
        'new' => 'nuevo',
    ],
];
