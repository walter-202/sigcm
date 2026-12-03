<?php

declare(strict_types=1);

/**
 * Plantillas de permisos por rol (P1-N).
 *
 * La pantalla de roles de Shield ofrece aplicar el conjunto exacto que siembra
 * `RolesAndPermissionsSeeder`, para no reconstruir la matriz permiso a permiso.
 */
return [
    'edit_title' => 'Editar :label',
    'view_title' => 'Rol :label',
    'create_title' => 'Nuevo rol',
    'templates' => [
        'label' => 'Aplicar plantilla de rol',
        'help' => 'Marca los permisos de la plantilla elegida. Después puedes ajustar a mano antes de guardar.',
        'apply' => 'Aplicar plantilla',
        'applied' => 'Plantilla aplicada. Revisa los permisos y guarda.',
        'recepcion' => 'Recepción: agenda, pacientes y cobros de ventanilla',
        'medico' => 'Médico: práctica clínica del expediente',
        'admin_sede' => 'Administrador de sede: su sede, sus servicios, su caja y verificación',
    ],
];
