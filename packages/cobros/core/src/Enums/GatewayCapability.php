<?php

declare(strict_types=1);

namespace Walter\Cobros\Enums;

/**
 * Capacidades que un driver puede declarar en `Gateway::capabilities()`.
 */
enum GatewayCapability: string
{
    case QrCharges = 'qr_charges';
    case ChargeStatus = 'charge_status';
    case CancelQr = 'cancel_qr';
    case Webhooks = 'webhooks';
    case PaidCharges = 'paid_charges';
    case Statements = 'statements';
    case Payouts = 'payouts';
    case Accounts = 'accounts';
    case Refunds = 'refunds';
}
