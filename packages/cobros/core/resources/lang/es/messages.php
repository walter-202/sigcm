<?php

return [
    'review' => [
        'overpayment' => 'El monto recibido supera el saldo del cobro: revisar antes de cerrar la caja.',
        'late_payment' => 'Pago recibido después de vencer el QR sobre un cobro ya pagado: revisar.',
        'cancel_not_confirmed' => 'El banco no confirmó la anulación del QR: reintenta o revisa el cobro antes de generar otro.',
        'different_amount' => 'El banco informó un monto distinto al solicitado: revisar.',
    ],

    'errors' => [
        'cannot_void_paid' => 'No se puede anular un cobro que ya tiene pagos completados.',
        'charge_voided' => 'El cobro está anulado y no admite pagos.',
    ],

    'status' => [
        'pending' => 'Pendiente',
        'paid' => 'Pagado',
        'expired' => 'Vencido',
        'cancelled' => 'Anulado',
        'unknown' => 'Desconocido',
    ],
];
