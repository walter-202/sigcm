<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Data;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Walter\Cobros\Siat\Enums\SiatSector;

/**
 * Credenciales y parámetros fiscales de SIAT para una sede/tenant.
 */
final readonly class SiatCredentials
{
    public const string DRIVER = 'siat';

    public const int MODALIDAD_ELECTRONICA = 1;

    public const int MODALIDAD_COMPUTARIZADA = 2;

    public const int AMBIENTE_PRODUCCION = 1;

    public const int AMBIENTE_PILOTO = 2;

    public const int EMISION_ONLINE = 1;

    public const int TIPO_FACTURA_CREDITO_FISCAL = 1;

    public function __construct(
        public string $baseUrl,
        public string $token,
        public int $nit,
        public string $codigoSistema,
        public int $modalidad,
        public int $ambiente,
        public int $sucursal,
        public int $puntoVenta,
        public string $razonSocial,
        public string $municipio,
        public string $actividadEconomica,
        public string $codigoProductoSin,
        public string $codigoProducto,
        public int $unidadMedida,
        public string $leyenda,
        public SiatSector $sector = SiatSector::CompraVenta,
        public ?string $cuis = null,
        public ?CarbonInterface $cuisExpiresAt = null,
        public ?string $cufd = null,
        public ?string $cufdControl = null,
        public ?CarbonInterface $cufdExpiresAt = null,
        public ?string $cufdAddress = null,
    ) {}

    public static function defaultBaseUrl(): string
    {
        return rtrim((string) config(
            'cobros-siat.default_base_url',
            'https://pilotosiatservicios.impuestos.gob.bo/v2',
        ), '/');
    }

    public static function empty(): self
    {
        return new self(
            baseUrl: self::defaultBaseUrl(),
            token: '',
            nit: 0,
            codigoSistema: '',
            modalidad: self::MODALIDAD_COMPUTARIZADA,
            ambiente: self::AMBIENTE_PILOTO,
            sucursal: 0,
            puntoVenta: 0,
            razonSocial: '',
            municipio: '',
            actividadEconomica: '',
            codigoProductoSin: '',
            codigoProducto: 'SERVICIO',
            unidadMedida: 58,
            leyenda: '',
            sector: SiatSector::CompraVenta,
        );
    }

    /**
     * Reconstruye las credenciales desde el payload cifrado y la configuración pública.
     *
     * @param  array<string, mixed>  $secretPayload
     * @param  array<string, mixed>  $publicConfig
     */
    public static function fromArrays(array $secretPayload, array $publicConfig): self
    {
        $merged = array_merge($publicConfig, $secretPayload);
        $sectorRaw = (int) ($merged['sector'] ?? SiatSector::CompraVenta->value);
        $sector = SiatSector::tryFrom($sectorRaw) ?? SiatSector::CompraVenta;

        return new self(
            baseUrl: rtrim(trim((string) ($merged['base_url'] ?? self::defaultBaseUrl())), '/'),
            token: (string) ($merged['token'] ?? ''),
            nit: (int) ($merged['nit'] ?? 0),
            codigoSistema: trim((string) ($merged['codigo_sistema'] ?? '')),
            modalidad: (int) ($merged['modalidad'] ?? self::MODALIDAD_COMPUTARIZADA),
            ambiente: self::parseAmbiente($merged['ambiente'] ?? null),
            sucursal: (int) ($merged['sucursal'] ?? 0),
            puntoVenta: (int) ($merged['punto_venta'] ?? 0),
            razonSocial: trim((string) ($merged['razon_social'] ?? '')),
            municipio: trim((string) ($merged['municipio'] ?? '')),
            actividadEconomica: trim((string) ($merged['actividad_economica'] ?? '')),
            codigoProductoSin: trim((string) ($merged['codigo_producto_sin'] ?? '')),
            codigoProducto: trim((string) ($merged['codigo_producto'] ?? 'SERVICIO')),
            unidadMedida: (int) ($merged['unidad_medida'] ?? 58),
            leyenda: trim((string) ($merged['leyenda'] ?? '')),
            sector: $sector,
            cuis: self::nullableString($merged['cuis'] ?? null),
            cuisExpiresAt: self::nullableTime($merged['cuis_expires_at'] ?? null),
            cufd: self::nullableString($merged['cufd'] ?? null),
            cufdControl: self::nullableString($merged['cufd_control'] ?? null),
            cufdExpiresAt: self::nullableTime($merged['cufd_expires_at'] ?? null),
            cufdAddress: self::nullableString($merged['cufd_address'] ?? null),
        );
    }

    public function isComplete(): bool
    {
        return $this->baseUrl !== ''
            && $this->token !== ''
            && $this->nit > 0
            && $this->codigoSistema !== ''
            && in_array($this->ambiente, [self::AMBIENTE_PRODUCCION, self::AMBIENTE_PILOTO], true)
            && $this->razonSocial !== ''
            && $this->municipio !== ''
            && $this->actividadEconomica !== ''
            && $this->codigoProductoSin !== ''
            && $this->codigoProducto !== ''
            && $this->leyenda !== '';
    }

    public function isComputarizada(): bool
    {
        return $this->modalidad === self::MODALIDAD_COMPUTARIZADA;
    }

    public function freshCuis(?CarbonInterface $now = null): ?string
    {
        if ($this->cuis === null || $this->cuisExpiresAt === null) {
            return null;
        }

        $reference = $now ?? now();

        return $this->cuisExpiresAt->gt($reference->copy()->addDay()) ? $this->cuis : null;
    }

    /**
     * @return array{codigo: string, control: string, direccion: ?string}|null
     */
    public function freshCufd(?CarbonInterface $now = null): ?array
    {
        if ($this->cufd === null || $this->cufdControl === null || $this->cufdExpiresAt === null) {
            return null;
        }

        $reference = $now ?? now();

        if ($this->cufdExpiresAt->lte($reference->copy()->addMinutes(5))) {
            return null;
        }

        return [
            'codigo' => $this->cufd,
            'control' => $this->cufdControl,
            'direccion' => $this->cufdAddress,
        ];
    }

    /**
     * Material sensible que se almacena cifrado en `cobros_credentials.payload`.
     *
     * @return array{token: string}
     */
    public function toSecretPayload(): array
    {
        return [
            'token' => $this->token,
        ];
    }

    /**
     * Datos fiscales y códigos vigentes almacenados en `cobros_credentials.public_config`.
     *
     * @return array<string, mixed>
     */
    public function toPublicConfig(): array
    {
        return [
            'base_url' => $this->baseUrl,
            'nit' => $this->nit,
            'codigo_sistema' => $this->codigoSistema,
            'modalidad' => $this->modalidad,
            'ambiente' => $this->ambiente,
            'sucursal' => $this->sucursal,
            'punto_venta' => $this->puntoVenta,
            'razon_social' => $this->razonSocial,
            'municipio' => $this->municipio,
            'actividad_economica' => $this->actividadEconomica,
            'codigo_producto_sin' => $this->codigoProductoSin,
            'codigo_producto' => $this->codigoProducto,
            'unidad_medida' => $this->unidadMedida,
            'leyenda' => $this->leyenda,
            'sector' => $this->sector->value,
            'cuis' => $this->cuis,
            'cuis_expires_at' => $this->cuisExpiresAt?->toIso8601String(),
            'cufd' => $this->cufd,
            'cufd_control' => $this->cufdControl,
            'cufd_expires_at' => $this->cufdExpiresAt?->toIso8601String(),
            'cufd_address' => $this->cufdAddress,
        ];
    }

    /**
     * @param  array<string, mixed>  $codes
     */
    public function withCodes(array $codes): self
    {
        return self::fromArrays(
            $this->toSecretPayload(),
            array_merge($this->toPublicConfig(), $codes),
        );
    }

    private static function parseAmbiente(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        return (int) $value;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    }

    private static function nullableTime(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Carbon::parse($value);
    }
}
