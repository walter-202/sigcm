<?php

return [
    'appointment_status' => [
        'pending' => 'Pendiente',
        'confirmed' => 'Confirmada',
        'checked_in' => 'En sala',
        'completed' => 'Completada',
        'cancelled' => 'Cancelada',
        'no_show' => 'No asistió',
        'expired' => 'Vencida',
    ],

    'appointment_status_description' => [
        'pending' => 'Cita agendada que aún no se confirma con el paciente.',
        'confirmed' => 'El paciente confirmó su asistencia.',
        'checked_in' => 'El paciente llegó y está en sala de espera.',
        'completed' => 'La consulta se registró y la cita quedó cerrada.',
        'cancelled' => 'La cita se anuló y el motivo quedó registrado.',
        'no_show' => 'El paciente no acudió a la cita.',
        'expired' => 'La cita pasó su tolerancia y ya no ocupa la agenda.',
    ],

    'consultation_status' => [
        'draft' => 'Borrador',
        'signed' => 'Firmada',
    ],

    'consultation_status_description' => [
        'draft' => 'Nota clínica editable que todavía no forma parte del expediente.',
        'signed' => 'Consulta firmada e inmutable dentro de la historia clínica.',
    ],

    'episode_status' => [
        'active' => 'Activo',
        'resolved' => 'Resuelto',
        'suspended' => 'Suspendido',
    ],

    'follow_up_status' => [
        'pending' => 'Pendiente',
        'scheduled' => 'Cita programada',
        'completed' => 'Cumplido',
        'missed' => 'Incumplido',
        'cancelled' => 'Cancelado',
    ],

    'episode_status_description' => [
        'active' => 'Episodio clínico en seguimiento.',
        'resolved' => 'Episodio cerrado con su desenlace registrado.',
        'suspended' => 'Episodio pausado temporalmente, pendiente de retomar.',
    ],

    'prescription_status' => [
        'draft' => 'Borrador',
        'issued' => 'Emitida',
        'replaced' => 'Sustituida',
        'void' => 'Anulada',
    ],

    'order_status' => [
        'ordered' => 'Solicitada',
        'completed' => 'Completada',
        'cancelled' => 'Cancelada',
    ],

    'report_status' => [
        'received' => 'Recibido',
        'reviewed' => 'Revisado',
        'amended' => 'Enmendado',
    ],

    'allergy_severity' => [
        'mild' => 'Leve',
        'moderate' => 'Moderada',
        'severe' => 'Severa',
    ],

    'document_type' => [
        'CI' => 'Cédula de identidad',
        'PASAPORTE' => 'Pasaporte',
    ],

    'sex' => [
        'F' => 'Femenino',
        'M' => 'Masculino',
        'OTRO' => 'Otro',
        'NO_INFORMADO' => 'No informado',
    ],

    'role' => [
        'super_admin' => 'Superadministrador',
        'medico' => 'Médico',
        'recepcion' => 'Recepción',
        'admin_sede' => 'Administrador de sede',
    ],
];
