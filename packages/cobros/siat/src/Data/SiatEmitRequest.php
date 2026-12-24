<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Data;

use Carbon\CarbonInterface;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Siat\Enums\SiatSector;

/**
 * Solicitud de emisión de factura SIAT sobre un cobro pagado.
 */
final readonly class SiatEmitRequest
{
    /**
     * @param  list<SiatInvoiceItem>  $items
     */
    public function __construct(
        public Charge $charge,
        public SiatBuyer $buyer,
        public array $items = [],
        public string $issuedBy = 'caja',
        public ?int $emittedByUserId = null,
        public string $issuerAddress = '',
        public string $issuerPhone = '0',
        public ?PaymentMethod $paymentMethod = null,
        public ?SiatSector $sector = null,
        public ?SiatHospitalMetadata $hospitalMetadata = null,
        public ?string $environment = null,
        public ?CarbonInterface $issuedAt = null,
    ) {}
}
