<?php

declare(strict_types=1);

return [
    'status' => [
        'waiting' => 'En espera',
        'offered' => 'Cupo ofrecido',
        'booked' => 'Reservada',
        'expired' => 'Vencida',
        'cancelled' => 'Cancelada',
    ],
    'errors' => [
        'past_slot' => 'No se puede inscribir en lista de espera para una franja horaria pasada.',
        'invalid_range' => 'La hora de finalización debe ser posterior a la hora de inicio.',
        'already_waiting' => 'El suscriptor ya tiene una inscripción activa en lista de espera para esa franja.',
        'slot_currently_available' => 'La franja seleccionada tiene cupo disponible; reserve directamente.',
        'cannot_leave' => 'Solo se puede abandonar una entrada en estado pendiente u ofrecida.',
    ],
];
