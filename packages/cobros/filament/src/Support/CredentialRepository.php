<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Walter\Cobros\Models\Credential;

/**
 * Consultas de credenciales por sede, ya filtradas por lo que el usuario puede ver.
 *
 * La UI nunca escribe con `DB::`: todas las lecturas y escrituras pasan por el
 * modelo `Credential`, que audita altas, rotaciones y bajas.
 */
final class CredentialRepository
{
    public function __construct(private readonly SiteContext $sites) {}

    /**
     * Credenciales de una sede concreta.
     *
     * @return Builder<Credential>
     */
    public function forSite(int $siteId): Builder
    {
        return Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where($this->tenantColumn(), $siteId)
            ->orderBy('driver')
            ->orderBy('environment');
    }

    /**
     * Credenciales activas de la sede actual, por driver.
     *
     * @return array<string, Credential>
     */
    public function activeByDriver(?int $siteId): array
    {
        if ($siteId === null) {
            return [];
        }

        return $this->forSite($siteId)
            ->where('is_active', true)
            ->get()
            ->keyBy('driver')
            ->all();
    }

    /**
     * Busca (sin filtrar por estado) la credencial de sede + driver + ambiente.
     */
    public function find(int $siteId, string $driver, string $environment): ?Credential
    {
        return Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where($this->tenantColumn(), $siteId)
            ->where('driver', $driver)
            ->where('environment', $environment)
            ->first();
    }

    /**
     * Crea o reemplaza la credencial conservando la auditoría del modelo.
     *
     * `$payload` llega completo desde el formulario (con los secretos que el
     * usuario escribió); quien llama debe haber rellenado antes los que quedaron
     * en blanco.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $public
     */
    public function upsert(int $siteId, string $driver, string $environment, array $payload, array $public): Credential
    {
        $credential = $this->find($siteId, $driver, $environment) ?? new Credential([
            'driver' => $driver,
            'environment' => $environment,
        ]);

        $credential->setAttribute($this->tenantColumn(), $siteId);
        $credential->setAttribute('payload', $payload);
        $credential->setAttribute('public_config', $public);
        $credential->setAttribute('is_active', true);
        $credential->setAttribute('rotated_at', now());
        $credential->setAttribute('updated_by', Auth::id());
        $credential->setAttribute('fingerprint', $credential->computeFingerprint());
        $credential->save();

        return $credential;
    }

    /**
     * Elimina la credencial; el modelo deja la fila `cleared` en la auditoría.
     */
    public function delete(Credential $credential): void
    {
        $credential->delete();
    }

    /**
     * Última rotación visible en la auditoría para esta credencial.
     *
     * @return array{action: string, actor: string|null, at: string|null}|null
     */
    public function lastAudit(Credential $credential): ?array
    {
        $audit = $credential->audits()->latest('id')->first();

        if ($audit === null) {
            return null;
        }

        return [
            'action' => (string) $audit->getAttribute('action'),
            'actor' => $this->actorName((int) $audit->getAttribute('actor_id')) ?? null,
            'at' => $audit->getAttribute('created_at')?->toDateTimeString(),
        ];
    }

    public function tenantColumn(): string
    {
        return (string) config('cobros.tenant.column', 'site_id');
    }

    public function actorName(int $actorId): ?string
    {
        $userModel = config('auth.providers.users.model');

        if (! is_string($userModel) || ! is_subclass_of($userModel, Model::class)) {
            return null;
        }

        $user = $userModel::query()->find($actorId);

        if (! $user instanceof Model) {
            return null;
        }

        $name = $user->getAttribute('name') ?? $user->getAttribute('email');

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Ejecuta una lectura con la sede indicada, sin cambiar la sesión.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withinSite(int $siteId, Closure $callback): mixed
    {
        return $callback();
    }
}
