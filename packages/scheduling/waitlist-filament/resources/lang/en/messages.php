<?php

declare(strict_types=1);

return [
    'nav' => 'Waitlist',
    'singular' => 'Waitlist Entry',
    'plural' => 'Waitlist Entries',
    'columns' => [
        'resource_key' => 'Resource / Service',
        'slot_starts_at' => 'Starts at',
        'slot_ends_at' => 'Ends at',
        'subscriber' => 'Subscriber',
        'priority' => 'Priority',
        'status' => 'Status',
        'offer_expires_at' => 'Offer expires',
    ],
    'actions' => [
        'reconcile' => 'Offer next',
        'leave' => 'Cancel entry',
        'process_due' => 'Process due',
    ],
    'messages' => [
        'offered' => 'Slot offered to the next subscriber in queue.',
        'no_offer' => 'No new offer available for this timeslot.',
        'cancelled' => 'Waitlist entry cancelled.',
        'processed' => 'Processed: :expired expired, :offered offered.',
        'error' => 'Could not complete the operation.',
    ],
];
