<?php

declare(strict_types=1);

namespace Walter\Cobros\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Exceptions\Rejected;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Support\CredentialStore;
use Walter\Cobros\Support\GatewayThrottle;

/**
 * Diagnóstico del módulo de cobros.
 *
 * Valida el esquema de las tablas, que la URL base sea HTTPS, que no haya un
 * host de sandbox en producción y ejecuta `healthCheck()` del driver. No imprime
 * credenciales.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'cobros:doctor
        {--tenant= : Sede a revisar (null = todas)}
        {--driver= : Driver a revisar (por defecto el configurado)}';

    protected $description = 'Valida la configuración y la conectividad del módulo de cobros';

    public function handle(CredentialStore $credentials): int
    {
        $tenant = $this->option('tenant');
        $tenantId = $tenant === null ? null : (int) $tenant;

        /** @var string $driver */
        $driver = $this->option('driver') ?? (string) config('cobros.default', 'fake');

        $this->components->info("Diagnóstico de cobros: driver [{$driver}], tenant [".($tenantId ?? 'todos').']');

        $ok = $this->checkSchema();

        /** @var Gateway $gateway */
        $gateway = Cobros::driver($driver);
        $context = $credentials->contextFor($driver, $tenantId);

        $baseUrl = (string) ($context->options['base_url'] ?? '');

        if ($baseUrl === '') {
            $this->components->warn('No hay URL base configurada para el driver.');
        }

        $ok = $this->checkBaseUrl($baseUrl, $context->isProduction()) && $ok;

        $missing = [];

        foreach ($gateway->credentialSchema() as $key => $definition) {
            $value = $context->credentials[$key] ?? $context->options[$key] ?? null;

            if (($definition['required'] ?? false) && blank($value)) {
                $missing[] = $key;
            }
        }

        // El healthCheck pega al banco, así que consume cuota del throttle por
        // driver + tenant igual que cualquier otra llamada saliente. Se aplica
        // antes de validar credenciales: un diagnóstico también es una llamada.
        try {
            app(GatewayThrottle::class)->hit($driver, $tenantId);
        } catch (Rejected $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($missing !== []) {
            $this->components->error('Faltan credenciales: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $this->components->task('Credenciales completas', fn (): bool => true);

        $health = $gateway->healthCheck($context);

        $health->ok
            ? $this->components->task('healthCheck', fn (): bool => true)
            : $this->components->error("healthCheck: {$health->message}");

        return $ok && $health->ok ? self::SUCCESS : self::FAILURE;
    }

    private function checkSchema(): bool
    {
        $required = [
            'cobros_charges',
            'cobros_payments',
            'cobros_attempts',
            'cobros_webhook_calls',
            'cobros_credentials',
            'cobros_credential_audits',
        ];

        $missing = array_values(array_filter(
            $required,
            static fn (string $table): bool => ! Schema::hasTable($table),
        ));

        if ($missing !== []) {
            $this->components->error('Faltan tablas: '.implode(', ', $missing));

            return false;
        }

        $this->components->task('Esquema de tablas completo', fn (): bool => true);

        return true;
    }

    private function checkBaseUrl(string $baseUrl, bool $isProduction): bool
    {
        if ($baseUrl === '') {
            return true;
        }

        if (! str_starts_with(strtolower($baseUrl), 'https://')) {
            $this->components->error("La URL base debe usar HTTPS: {$baseUrl}");

            return false;
        }

        if ($isProduction && preg_match('/sandbox|test|dev|staging/i', $baseUrl) === 1) {
            $this->components->error('En producción no se permite un host de pruebas.');

            return false;
        }

        $this->components->task('URL base válida', fn (): bool => true);

        return true;
    }
}
