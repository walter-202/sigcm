<?php

return [
    'nav' => 'Caja',
    'title' => 'Caja diaria',
    'subtitle' => 'Apertura, cobros y cierre por sede.',

    'charges' => [
        'nav' => 'Cobros',
        'title' => 'Cobros',
        'section' => 'Detalle del cobro',
        'fields' => [
            'code' => 'Código',
            'concept' => 'Concepto',
            'status' => 'Estado',
            'id' => 'N.º',
            'amount' => 'Monto',
            'paid' => 'Pagado',
            'reference' => 'Referencia',
            'appointment' => 'Cita',
            'created_at' => 'Creado',
            'no_charge' => 'Sin cobro',
        ],
        'tabs' => [
            'all' => 'Todos',
            'pending' => 'Por verificar',
        ],
    ],

    'charge_states' => [
        'open' => 'Pendiente',
        'paid' => 'Pagado',
        'voided' => 'Anulado',
        'requires_review' => 'En revisión',
    ],

    'actions' => [
        'register_payment' => 'Registrar pago',
        'verify_payment' => 'Verificar pago',
        'reject_payment' => 'Rechazar pago',
        'open_session' => 'Abrir caja',
        'close_session' => 'Cerrar caja',
        'export_report' => 'Exportar reporte',
        'open_receipt' => 'Abrir comprobante',
    ],

    'fields' => [
        'method' => 'Método',
        'amount' => 'Monto',
        'reference' => 'Referencia o comprobante',
        'receipt' => 'Adjunto del comprobante',
        'pending_payment' => 'Pago pendiente',
        'rejection_reason' => 'Motivo del rechazo',
        'opening_amount' => 'Monto inicial',
        'counted_amount' => 'Efectivo contado',
        'notes' => 'Observaciones',
        'user' => 'Cajero',
        'site' => 'Sede',
        'opened_at' => 'Apertura',
        'closed_at' => 'Cierre',
        'expected' => 'Esperado',
        'difference' => 'Diferencia',
        'status' => 'Estado',
        'id' => 'N.º',
        'cash_total' => 'Efectivo',
        'transfer_total' => 'Transferencias',
    ],

    'methods' => [
        'cash' => 'Efectivo',
        'transfer' => 'Transferencia',
        'card' => 'Tarjeta',
        'voucher' => 'Voucher',
        'qr' => 'QR',
    ],

    'section_totals' => 'Resumen de cierre',
    'section_payments' => 'Pagos de la caja',

    'payment_status' => [
        'processing' => 'En proceso',
        'pending_verification' => 'Pendiente de verificación',
        'completed' => 'Completado',
        'rejected' => 'Rechazado',
        'requires_review' => 'En revisión',
        'cancelled' => 'Anulado',
    ],

    'session_states' => [
        'open' => 'Abierta',
        'closed' => 'Cerrada',
    ],

    'filters' => [
        'today' => 'Solo hoy',
    ],

    'messages' => [
        'payment_registered' => 'Pago registrado.',
        'payment_verified' => 'Pago verificado.',
        'payment_rejected' => 'Pago rechazado.',
        'receipt_attached' => 'Comprobante adjunto :reference',
        'balance_help' => 'Saldo pendiente: :balance',
        'receipt_file_help' => 'Adjunta el comprobante (PDF o imagen) para que otra persona lo verifique.',
        'session_opened' => 'Caja abierta.',
        'session_closed' => 'Caja cerrada.',
    ],

    'notifications' => [
        'pending_title' => 'Transferencia por verificar',
        'pending_body' => 'Llegó un pago de :amount con referencia :reference. Revísalo y confírmalo.',
        'verified_title' => 'Pago verificado',
        'verified_body' => 'Se confirmó tu pago de :amount con referencia :reference.',
        'rejected_title' => 'Pago rechazado',
        'rejected_body' => 'Se rechazó tu pago de :amount con referencia :reference. Motivo: :reason',
        'open_charge' => 'Abrir cobro',
    ],

    'errors' => [
        'charge_has_payments' => 'El cobro ya tiene pagos. Anula el cobro y vuelve a emitirlo.',
        'cash_session_required' => 'Necesitas una caja abierta para registrar efectivo.',
        'session_already_open' => 'Ya tienes una caja abierta en esta sede.',
        'session_closed' => 'La caja está cerrada y no se puede editar.',
        'difference_reason_required' => 'Si hay diferencia, escribe el motivo del cierre.',
        'site_required' => 'Elige una sede antes de abrir la caja.',
        'reference_required' => 'Los pagos que no son en efectivo necesitan una referencia.',
        'duplicate_reference' => 'Ya existe un pago con esa referencia en esta sede.',
        'receipt_required' => 'Adjunta el comprobante para verificar el pago.',
        'receipt_missing' => 'El pago no tiene comprobante adjunto.',
        'rejection_reason_required' => 'Para rechazar un pago hay que indicar el motivo.',
        'amount_must_be_positive' => 'El importe debe ser mayor que cero.',
        'opening_must_not_be_negative' => 'El monto inicial no puede ser negativo.',
        'counted_must_not_be_negative' => 'El efectivo contado no puede ser negativo.',
        'charge_voided' => 'El cobro está anulado y no admite pagos.',
        'charge_already_paid' => 'El cobro ya está pagado y no admite otro pago.',
        'charge_refund_pending' => 'El cobro tiene una devolución pendiente y no admite otro pago.',
        'charge_voided_verification' => 'El cobro está anulado: el pago queda en revisión.',
        'charge_voided_system_reason' => 'Cobro anulado por cancelación de la cita.',
        'session_not_owned' => 'Esa caja no te pertenece.',
        'payment_not_pending' => 'Ese pago ya no está pendiente de verificación.',
    ],
];
