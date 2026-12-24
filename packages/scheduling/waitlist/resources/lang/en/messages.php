<?php

declare(strict_types=1);

return [
    'status' => [
        'waiting' => 'Waiting',
        'offered' => 'Offered',
        'booked' => 'Booked',
        'expired' => 'Expired',
        'cancelled' => 'Cancelled',
    ],
    'errors' => [
        'past_slot' => 'Cannot join a waitlist for a past timeslot.',
        'invalid_range' => 'End time must be after start time.',
        'already_waiting' => 'The subscriber is already actively waiting for this timeslot.',
        'slot_currently_available' => 'This timeslot currently has availability; book directly instead.',
        'cannot_leave' => 'Only waiting or offered entries can be cancelled.',
    ],
];
