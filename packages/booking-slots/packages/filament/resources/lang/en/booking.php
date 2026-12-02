<?php

declare(strict_types=1);

return [
    'slot_picker' => [
        'label' => 'Time slot',
        'date' => 'Date',
        'empty' => 'No time slots for the selected date.',
        'choose_date' => 'Choose a date to see the available slots.',
        'choose_resource' => 'Choose the professional or service first.',
        'full' => 'booked',
        'past' => 'past',
        'selected' => 'selected',
        'invalid' => 'The selected time slot is not valid.',
        'not_available' => 'The selected time slot is no longer available.',
        'suggestions' => 'Next available slots',
        'timezone' => 'Time in :timezone',
    ],

    'resources' => [
        'schedule' => [
            'label' => 'Schedule',
            'plural' => 'Schedules',
            'navigation' => 'Schedules',
        ],
        'exception' => [
            'label' => 'Holiday or exception',
            'plural' => 'Holidays and exceptions',
            'navigation' => 'Holidays and exceptions',
        ],
        'service_duration' => [
            'label' => 'Service duration',
            'plural' => 'Service durations',
            'navigation' => 'Service durations',
        ],
        'navigation_group' => 'Scheduling',
    ],

    'sections' => [
        'schedule' => 'Weekly schedule',
        'exception' => 'Exception',
        'scope' => 'Scope',
        'validity' => 'Validity',
    ],

    'fields' => [
        'resource' => 'Resource',
        'resource_type' => 'Resource type',
        'scope' => 'Site or scope',
        'scope_type' => 'Scope type',
        'scope_any' => 'No scope (all sites)',
        'scope_level' => 'Level',
        'service_type' => 'Service type',
        'service' => 'Service',
        'minutes' => 'Minutes',
        'day_of_week' => 'Day',
        'start_time' => 'From',
        'end_time' => 'To',
        'slot_minutes' => 'Slot duration (min)',
        'capacity' => 'Capacity per slot',
        'valid_from' => 'Valid from',
        'valid_until' => 'Valid until',
        'kind' => 'Type',
        'starts_on' => 'From date',
        'ends_on' => 'To date',
        'starts_at' => 'Start time',
        'ends_at' => 'End time',
        'reason' => 'Reason',
        'service' => 'Service',
        'minutes' => 'Minutes',
    ],

    'days' => [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ],

    'scope_levels' => [
        'global' => 'Global (whole system)',
        'scope' => 'By site or scope',
        'resource' => 'By resource',
    ],

    'kinds' => [
        'closed' => 'Closure or holiday',
        'extra_opening' => 'Extra opening',
    ],

    'table' => [
        'empty' => 'No records',
        'active' => 'Active',
        'date_range' => ':from to :to',
    ],

    'install' => [
        'publish_config' => 'Publish configuration',
        'publish_migrations' => 'Publish migrations',
        'run_migrations' => 'Run the migrations now?',
        'intro' => 'Installing the booking-slots scheduling plugin…',
        'adapters' => 'Bind the missing contracts in your application:',
        'next_steps' => 'Register the plugin in the panel and publish your own adapters (see README).',
        'done' => 'Done.',
    ],
];
