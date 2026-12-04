<?php

return [
    'nav' => 'Servicios',
    'title' => 'Catálogo de servicios',
    'subtitle' => 'Duración y precios por sede y vigencia.',

    'section' => 'Datos del servicio',
    'section_prices' => 'Precios y vigencias',

    'fields' => [
        'name' => 'Nombre',
        'service' => 'Servicio',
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
        'empty' => 'Este servicio todavía no tiene precios configurados.',
        'empty_description' => 'Agrega un precio con su vigencia para poder cobrar el servicio en las citas.',
        'model_label' => 'precio del servicio',
        'model_label_plural' => 'precios del servicio',
        'help' => 'Un precio con cobros asociados no se edita: cierra su vigencia y crea uno nuevo.',
        'site_not_allowed' => 'Solo puedes administrar los precios de tu sede.',
        'base_price_not_allowed' => 'El precio base (todas las sedes) lo define la administración general.',
    ],

    'empty' => [
        'heading' => 'Aún no hay servicios',
        'description' => 'Crea el primer servicio del catálogo para poder cobrarlo en las citas.',
    ],

    'messages' => [
        'created' => 'Servicio creado.',
        'updated' => 'Servicio actualizado.',
        'no_price' => 'Este servicio no tiene precio vigente para la sede: la cita se creará sin cobro.',
        'price_for_site' => 'Precio para esta sede: :price',
        'overlap' => 'Ya existe un precio de este servicio para esa sede en ese rango de fechas.',
        'service_change_syncs_charge' => 'Al guardar, el cobro de la cita se crea o actualiza con el precio vigente.',
    ],
];
