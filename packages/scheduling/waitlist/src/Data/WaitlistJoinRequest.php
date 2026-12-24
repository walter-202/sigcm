<?php

declare(strict_types=1);

namespace Walter\Waitlist\Data;

use Carbon\CarbonInterface;

/**
 * Solicitud de inscripción en la cola de espera para una franja ocupada.
 */
final readonly class WaitlistJoinRequest
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public ?int $tenantId,
        public string $resourceKey,
        public CarbonInterface $startsAt,
        public CarbonInterface $endsAt,
        public string $subscriberType,
        public int $subscriberId,
        public int $priority = 0,
        public ?int $createdBy = null,
        public array $metadata = [],
        public bool $rejectIfAvailable = false,
    ) {}
}
