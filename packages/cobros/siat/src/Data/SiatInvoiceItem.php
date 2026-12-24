<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Data;

use InvalidArgumentException;
use Walter\Cobros\Money;

/**
 * Línea de detalle de factura SIAT (compatible con Sector 1 y Sector 17 Hospitales/Clínicas).
 */
final readonly class SiatInvoiceItem
{
    public function __construct(
        public string $description,
        public int $unitPriceCents,
        public int $quantity = 1,
        public int $discountCents = 0,
        public ?string $actividadEconomica = null,
        public ?string $codigoProductoSin = null,
        public ?string $codigoProducto = null,
        public ?int $unidadMedida = null,
        // Campos específicos de Documento Sector 17 (Hospitales/Clínicas)
        public ?string $especialidad = null,
        public ?string $especialidadDetalle = null,
        public ?int $nroQuirofanoSalaOperaciones = null,
        public ?string $especialidadMedico = null,
        public ?string $nombreApellidoMedico = null,
        public ?string $nitDocumentoMedico = null,
        public ?string $nroMatriculaMedico = null,
        public ?int $nroFacturaMedico = null,
    ) {
        if ($this->unitPriceCents <= 0) {
            throw new InvalidArgumentException('El precio unitario del ítem SIAT debe ser positivo.');
        }

        if ($this->quantity <= 0) {
            throw new InvalidArgumentException('La cantidad del ítem SIAT debe ser al menos 1.');
        }

        if ($this->discountCents < 0) {
            throw new InvalidArgumentException('El descuento del ítem SIAT no puede ser negativo.');
        }
    }

    public function subTotalCents(): int
    {
        return max(0, ($this->unitPriceCents * $this->quantity) - $this->discountCents);
    }

    public function unitPriceDecimal(): string
    {
        return (new Money($this->unitPriceCents))->toDecimalString();
    }

    public function discountDecimal(): string
    {
        return (new Money($this->discountCents))->toDecimalString();
    }

    public function subTotalDecimal(): string
    {
        return (new Money($this->subTotalCents()))->toDecimalString();
    }
}
