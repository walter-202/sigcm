<?php

declare(strict_types=1);

return [
    'nav' => 'Lista de espera',
    'singular' => 'Entrada en espera',
    'plural' => 'Lista de espera',
    'tabs' => [
        'all' => 'Todas',
        'offered' => 'Ofertas',
        'waiting' => 'En espera',
        'booked' => 'Reservadas',
        'expired' => 'Vencidas',
        'cancelled' => 'Canceladas',
    ],
    'columns' => [
        'resource_key' => 'Recurso / Servicio',
        'slot_starts_at' => 'Inicio',
        'slot_ends_at' => 'Fin',
        'subscriber' => 'Suscriptor',
        'priority' => 'Prioridad',
        'status' => 'Estado',
        'offer_expires_at' => 'Oferta vence',
    ],
    'actions' => [
        'reconcile' => 'Ofrecer siguiente',
        'leave' => 'Cancelar entrada',
        'process_due' => 'Procesar vencidas',
    ],
    'messages' => [
        'elapsed' => 'Oferta vencida',
        'remaining' => 'Queda :count min|Quedan :count min',
        'offered' => 'Cupo ofrecido al siguiente suscriptor en la cola.',
        'no_offer' => 'No hay ofertas nuevas disponibles para esta franja.',
        'cancelled' => 'Entrada cancelada correctamente.',
        'processed' => 'Procesadas: :expired vencidas, :offered ofrecidas.',
        'error' => 'No se pudo completar la operación.',
    ],
];
