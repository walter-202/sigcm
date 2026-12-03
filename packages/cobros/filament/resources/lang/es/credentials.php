<?php

return [
    'nav' => 'Credenciales de cobro',
    'title' => 'Credenciales de cobro por sede',
    'subtitle' => 'Configuración del banco por sede y ambiente. Los secretos guardados nunca se muestran; se reemplazan o se eliminan con confirmación.',
    'all_sites' => 'Todas las sedes',

    'sections' => [
        'selection' => 'Sede, banco y ambiente',
        'credential' => 'Credenciales del banco',
        'current' => 'Estado actual',
        'audit' => 'Última rotación',
    ],

    'fields' => [
        'site' => 'Sede',
        'driver' => 'Banco',
        'environment' => 'Ambiente',
        'fingerprint' => 'Huella',
        'account' => 'Cuenta de abono (últimos 4)',
        'rotated_at' => 'Rotada el',
        'updated_by' => 'Modificada por',
        'last_action' => 'Último cambio',
        'stored' => 'Valor guardado',
    ],

    'environments' => [
        'production' => 'Producción',
        'sandbox' => 'Pruebas (sandbox)',
    ],

    'drivers' => [
        'baneco' => 'Baneco (QR Simple)',
        'fake' => 'Banco de pruebas',
    ],

    'secrets' => [
        'leave_blank' => 'Déjalo en blanco para no cambiar el valor guardado.',
        'stored' => 'Guardado: ••••••••',
        'not_stored' => 'Sin valor guardado.',
    ],

    'actions' => [
        'save' => 'Guardar credencial',
        'test' => 'Probar conexión',
        'delete' => 'Eliminar credencial',
        'back' => 'Volver a cobros',
        'cancel' => 'Cancelar',
    ],

    'confirm_delete' => '¿Eliminar la credencial de esta sede y banco? Esta acción no se puede deshacer y el cobro con QR dejará de estar disponible.',

    'messages' => [
        'saved' => 'Credencial guardada.',
        'unchanged' => 'No había cambios que guardar.',
        'deleted' => 'Credencial eliminada.',
        'site_required' => 'Elige una sede antes de continuar.',
        'no_credential' => 'No hay credencial guardada para esta sede, banco y ambiente.',
        'unknown_driver' => 'El banco seleccionado no está instalado en esta aplicación.',
        'missing_fields' => 'Faltan campos obligatorios: :fields',
        'test_ok' => 'Conexión correcta',
        'test_failed' => 'La prueba de conexión falló',
        'test_error' => 'No se pudo probar la conexión.',
        'invalid_site' => 'La sede seleccionada no es válida o no está a tu cargo.',
        'invalid_driver' => 'El banco seleccionado no es válido.',
        'invalid_environment' => 'El ambiente seleccionado no es válido.',
    ],

    'audit' => [
        'created' => 'Creada',
        'rotated' => 'Rotada',
        'cleared' => 'Eliminada',
        'by' => 'por :actor',
        'system' => 'proceso interno',
    ],
];
