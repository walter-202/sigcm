<?php

return [
    'charts' => [
        'appointments_by_status' => [
            'heading' => 'Distribución de citas médicas por estado',
        ],
        'clinical_activity_by_doctor' => [
            'heading' => 'Consultas médicas por profesional',
            'signed' => 'Firmadas',
            'draft' => 'Borrador',
        ],
    ],

    'actions' => [
        'export_patients' => 'Exportar pacientes',
        'export_appointments' => 'Exportar citas',
        'export_audit_events' => 'Exportar bitácora',
        'export_bulk' => 'Exportar selección',
    ],

    'columns' => [
        'id' => 'N.º',
        'full_name' => 'Paciente',
        'document_type' => 'Tipo de documento',
        'document_number' => 'Documento',
        'birth_date' => 'Fecha de nacimiento',
        'clinical_record' => 'Historia clínica',
        'phone' => 'Teléfono',
        'is_active' => 'Activo',
        'created_at' => 'Registrado el',
        'patient' => 'Paciente',
        'doctor' => 'Médico',
        'starts_at' => 'Inicio',
        'ends_at' => 'Fin',
        'status' => 'Estado',
        'consultation' => 'Consulta',
        'operation' => 'Operación',
        'entity_name' => 'Entidad',
        'entity_id' => 'ID de entidad',
        'actor' => 'Actor',
        'changed_fields' => 'Resumen',
        'occurred_at' => 'Fecha y hora',
    ],

    'values' => [
        'without_clinical_record' => 'Sin historia',
        'without_consultation' => 'Sin consulta',
        'system_actor' => 'Sistema / Interno',
    ],

    'notifications' => [
        'export_started' => 'Exportación iniciada',
        'export_completed' => 'Exportación completada',
        'export_completed_body' => 'Se exportaron :count registros.',
        'export_failed' => 'La exportación falló',
    ],

    'audit' => [
        'entity_name' => 'audit_events',
        'operation' => 'EXPORT',
        'changed_fields' => [
            'exported_entity' => 'entidad exportada',
            'row_count' => 'registros exportados',
            'format' => 'formato',
        ],
    ],
];
