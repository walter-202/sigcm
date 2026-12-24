<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Data;

/**
 * Metadatos de cabecera propios del Documento Sector 17 (Hospitales/Clínicas).
 */
final readonly class SiatHospitalMetadata
{
    public function __construct(
        public string $modalidadServicio = 'CONSULTA EXTERNA',
    ) {}
}
