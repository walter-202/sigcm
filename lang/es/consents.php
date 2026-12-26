<?php

declare(strict_types=1);

return [
    'types' => [
        'procedimiento' => 'Consentimiento para procedimiento',
        'rechazo' => 'Rechazo de tratamiento',
        'informacion' => 'Información al paciente',
        'tratamiento_datos' => 'Tratamiento de datos',
    ],
    'signers' => [
        'paciente' => 'Paciente',
        'representante' => 'Representante',
    ],
    'errors' => [
        'required' => 'La orden requiere un consentimiento vigente para este procedimiento. Revisa las constancias antes de registrar el informe.',
        'representative' => 'Se requiere representante si el paciente era menor al firmar o si se desconoce su fecha de nacimiento.',
        'template' => 'Selecciona una versión activa de la plantilla.',
        'document' => 'Elige un consentimiento informado escaneado del mismo paciente y de la consulta correspondiente.',
        'order' => 'Selecciona una orden pendiente de esta consulta.',
        'order_changed' => 'El estado de la orden cambió. Actualiza la consulta antes de registrar el informe.',
        'revoked' => 'Esta constancia ya se revocó.',
        'paper' => 'Confirma que la constancia se firmó en papel.',
        'before_order' => 'La fecha de firma no puede ser anterior a la orden.',
        'date' => 'La fecha de firma no puede ser anterior al nacimiento.',
    ],
];
