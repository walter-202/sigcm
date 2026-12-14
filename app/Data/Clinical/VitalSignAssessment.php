<?php

declare(strict_types=1);

namespace App\Data\Clinical;

/**
 * Evaluación clínica de un signo vital respecto a su catálogo en BD (#24).
 */
final readonly class VitalSignAssessment
{
    public function __construct(
        public string $status,
        public string $color,
        public string $label,
        public string $badgeText,
        public ?string $referenceRange,
        public string $unit,
        public ?string $alertMessage = null,
    ) {}

    public function isAbnormal(): bool
    {
        return in_array($this->status, ['low', 'high', 'invalid'], true);
    }
}
