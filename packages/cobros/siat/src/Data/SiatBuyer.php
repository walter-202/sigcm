<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Data;

/**
 * Datos fiscales mínimos del comprador/paciente (sin PHI clínico).
 */
final readonly class SiatBuyer
{
    public const int DOC_TYPE_CI = 1;

    public const int DOC_TYPE_CEX = 2;

    public const int DOC_TYPE_PASAPORTE = 3;

    public const int DOC_TYPE_OD = 4;

    public const int DOC_TYPE_NIT = 5;

    public function __construct(
        public string $name,
        public string $documentNumber,
        public int $documentTypeCode = self::DOC_TYPE_CI,
        public ?string $complement = null,
        public ?string $clientCode = null,
        public ?string $email = null,
    ) {}

    /**
     * Separa un CI boliviano con complemento (ej. "1234567-1A") en número y complemento.
     *
     * @return array{0: string, 1: ?string}
     */
    public function resolvedDocument(): array
    {
        $trimmed = trim($this->documentNumber);

        if ($trimmed === '') {
            return ['', null];
        }

        if ($this->complement !== null && trim($this->complement) !== '') {
            $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

            return [$digits !== '' ? $digits : $trimmed, strtoupper(trim($this->complement))];
        }

        if (str_contains($trimmed, '-')) {
            [$number, $comp] = explode('-', $trimmed, 2);
            $digits = preg_replace('/\D+/', '', $number) ?? '';
            $cleanComp = strtoupper(trim($comp));

            return [$digits !== '' ? $digits : trim($number), $cleanComp !== '' ? $cleanComp : null];
        }

        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';

        return [$digits !== '' ? $digits : $trimmed, null];
    }

    public function resolvedClientCode(): string
    {
        if ($this->clientCode !== null && trim($this->clientCode) !== '') {
            return mb_substr(trim($this->clientCode), 0, 100);
        }

        [$number] = $this->resolvedDocument();

        return $number !== '' ? 'CLI-'.$number : 'CLI-0';
    }
}
