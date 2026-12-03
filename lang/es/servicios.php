<?php

return [
    'nav' => 'Servicios',
    'title' => 'Catálogo de servicios',
    'subtitle' => 'Duración y precios por sede y vigencia.',

    'section' => 'Datos del servicio',
    'section_prices' => 'Precios y vigencias',

    'fields' => [
        'name' => 'Nombre',
        'specialty' => 'Especialidad',
        'duration_minutes' => 'Duración (minutos)',
        'description' => 'Descripción',
        'is_active' => 'Activo',
        'price' => 'Precio',
        'site' => 'Sede',
        'valid_from' => 'Vigente desde',
        'valid_to' => 'Vigente hasta',
        'currency' => 'Moneda',
        'current_price' => 'Precio vigente',
    ],

    'prices' => [
        'title' => 'Precios',
        'all_sites' => 'Todas las sedes (precio base)',
        'open_ended' => 'Sin fecha de cierre',
        'add' => 'Agregar precio',
        'help' => 'Un precio con cobros asociados no se edita: cierra su vigencia y crea uno nuevo.',
    ],

    'messages' => [
        'created' => 'Servicio creado.',
        'updated' => 'Servicio actualizado.',
        'no_price' => 'El servicio no tiene precio vigente para la sede de la cita.',
        'overlap' => 'Ya existe un precio de este servicio para esa sede en ese rango de fechas.',
    ],
];
