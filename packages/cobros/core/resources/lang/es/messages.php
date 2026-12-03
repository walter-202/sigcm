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
        'amount_must_be_positive' => 'El importe del pago debe ser mayor que cero.',
        'orphan_payment' => 'El pago no tiene un cobro visible: revisar antes de continuar.',
        'charge_voided' => 'El cobro está anulado y no admite pagos.',
    ],

    'payment_status' => [
        'processing' => 'En proceso',
        'pending_verification' => 'Pendiente de verificación',
        'completed' => 'Completado',
        'rejected' => 'Rechazado',
        'requires_review' => 'En revisión',
        'cancelled' => 'Anulado',
    ],

    'status' => [
        'pending' => 'Pendiente',
        'paid' => 'Pagado',
        'expired' => 'Vencido',
        'cancelled' => 'Anulado',
        'unknown' => 'Desconocido',
    ],
];
