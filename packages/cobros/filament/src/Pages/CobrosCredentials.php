<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use UnitEnum;
use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Contracts\HealthCheckResult;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Exceptions\CobrosException;
use Walter\Cobros\Facades\Cobros;
use Walter\Cobros\Filament\CobrosPlugin;
use Walter\Cobros\Filament\Support\CredentialPresenter;
use Walter\Cobros\Filament\Support\CredentialRepository;
use Walter\Cobros\Filament\Support\Permissions;
use Walter\Cobros\Filament\Support\QrChargeAvailability;
use Walter\Cobros\Filament\Support\SiteContext;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Support\GatewayThrottle;
use Walter\Cobros\Support\Redactor;

/**
 * Credenciales del banco por sede y ambiente.
 *
 * Reglas de la pantalla (SIG-COB-50):
 *
 * - Los campos secretos **siempre** se pintan vacíos: el valor guardado nunca
 *   vuelve al HTML ni al estado de Livewire.
 * - Dejar un secreto en blanco conserva el anterior; escribir uno lo rota y el
 *   modelo deja la fila de auditoría con las huellas.
 * - Eliminar exige confirmación y también deja auditoría.
 * - «Probar conexión» usa `Gateway::healthCheck()` con el throttle del núcleo y
 *   muestra el mensaje del driver, nunca el texto crudo del banco.
 */
class CobrosCredentials extends Page
{
    protected static ?string $slug = 'cobros/credenciales';

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected string $view = 'cobros-filament::pages.credentials';

    /** Sede cuyas credenciales se están editando. */
    public ?int $siteId = null;

    /** Driver seleccionado (baneco, fake, …). */
    public string $driver = 'baneco';

    /** Ambiente seleccionado (production, sandbox). */
    public string $environment = 'production';

    /**
     * Valores no secretos del formulario; los secretos van separados en
     * `$secrets` para no mezclarlos con lo que se puede mostrar.
     *
     * @var array<string, mixed>
     */
    public array $values = [];

    /**
     * Secretos escritos por el usuario en esta sesión de edición. Nunca se
     * rellenan desde la base.
     *
     * @var array<string, string|null>
     */
    public array $secrets = [];

    public bool $testing = false;

    public ?string $testMessage = null;

    public ?bool $testOk = null;

    public static function canAccess(): bool
    {
        return Permissions::viewCredentials(Auth::user());
    }

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return null;
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('cobros-filament::credentials.nav');
    }

    public function getTitle(): string|Htmlable
    {
        return __('cobros-filament::credentials.title');
    }

    public function getHeading(): string|Htmlable
    {
        return __('cobros-filament::credentials.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('cobros-filament::credentials.subtitle');
    }

    public function mount(): void
    {
        $sites = app(SiteContext::class);
        $this->siteId = $sites->currentId() ?? $sites->effectiveId();

        $this->loadCredential();
    }

    /**
     * Se dispara cuando la sede o el driver cambian en el formulario.
     */
    public function updatedSiteId(): void
    {
        $this->loadCredential();
    }

    public function updatedDriver(): void
    {
        $this->loadCredential();
    }

    public function updatedEnvironment(): void
    {
        $this->loadCredential();
    }

    /**
     * Carga el estado no secreto de la credencial seleccionada.
     *
     * Los secretos se vacían siempre: si había algo escrito para otra sede, no
     * debe viajar a esta.
     */
    public function loadCredential(): void
    {
        $this->values = [];
        $this->secrets = [];
        $this->testMessage = null;
        $this->testOk = null;

        $schema = CredentialPresenter::schema($this->driver);

        foreach ($schema as $key => $definition) {
            if ((bool) ($definition['secret'] ?? false)) {
                $this->secrets[$key] = null;

                continue;
            }

            $this->values[$key] = null;
        }

        $credential = $this->resolveCredential();

        if (! $credential instanceof Credential) {
            return;
        }

        /** @var array<string, mixed> $public */
        $public = (array) $credential->getAttribute('public_config');

        foreach ($schema as $key => $definition) {
            if ((bool) ($definition['secret'] ?? false)) {
                continue;
            }

            $this->values[$key] = $public[$key] ?? null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $sites = app(SiteContext::class);
        $credential = $this->resolveCredential();

        return [
            'schema' => CredentialPresenter::schema($this->driver),
            'credential' => $credential,
            'fingerprint' => CredentialPresenter::shortFingerprint($credential?->getAttribute('fingerprint')),
            'accountMask' => CredentialPresenter::accountMask($credential),
            'filledKeys' => $credential instanceof Credential ? CredentialPresenter::filledKeys($credential) : [],
            'rotatedAt' => $credential?->getAttribute('rotated_at')?->format('d/m/Y H:i'),
            'updatedBy' => $this->updatedByName($credential),
            'lastAudit' => $credential instanceof Credential ? app(CredentialRepository::class)->lastAudit($credential) : null,
            'siteOptions' => $sites->options(),
            'environmentOptions' => [
                'production' => __('cobros-filament::credentials.environments.production'),
                'sandbox' => __('cobros-filament::credentials.environments.sandbox'),
            ],
            'driverOptions' => $this->driverOptions(),
            'canUpdate' => Permissions::updateCredentials(Auth::user()),
            'canDelete' => Permissions::deleteCredentials(Auth::user()),
            'canTest' => Permissions::testCredentials(Auth::user()),
        ];
    }

    /**
     * Guarda: rota la credencial y deja auditoría en el modelo.
     */
    public function save(): void
    {
        abort_unless(Permissions::updateCredentials(Auth::user()), 403);

        $this->assertValidSelection();

        $schema = CredentialPresenter::schema($this->driver);
        $existing = $this->resolveCredential();

        /** @var array<string, mixed> $previousPayload */
        $previousPayload = $existing instanceof Credential
            ? (array) $existing->getAttribute('payload')
            : [];

        $payload = [];

        foreach ($schema as $key => $definition) {
            $isSecret = (bool) ($definition['secret'] ?? false);

            if ($isSecret) {
                $written = $this->secrets[$key] ?? null;

                // En blanco: se conserva el valor guardado. Si no había, se deja
                // fuera para que `assertComplete()` lo reporte en «Probar conexión».
                $value = filled($written) ? $written : ($previousPayload[$key] ?? null);
            } else {
                $value = $this->values[$key] ?? null;
            }

            if (filled($value)) {
                $payload[$key] = $value;
            }
        }

        $public = array_filter(
            $this->values,
            static fn (mixed $value): bool => filled($value),
        );

        if (isset($this->values['account_credit']) && filled($this->values['account_credit'])) {
            $public['account_masked'] = CredentialPresenter::maskAccount((string) $this->values['account_credit']);
        }

        // Sin cambios reales no se toca la credencial ni se escribe auditoría:
        // guardar dos veces el mismo formulario no debe rotar nada. Solo se
        // comparan los campos que administra este formulario (el payload puede
        // traer otros que el driver no expone en su esquema).
        $previousPayload = $existing instanceof Credential
            ? (array) $existing->getAttribute('payload')
            : [];

        // El estado anterior de un campo no secreto puede estar en `payload` o en
        // `public_config` (así lo guardaron versiones anteriores); se comparan
        // ambos contra lo que el formulario acaba de enviar.
        $previousPublic = $existing instanceof Credential
            ? (array) $existing->getAttribute('public_config')
            : [];

        $managedKeys = array_flip(array_keys($schema));
        $previousManaged = array_intersect_key([...$previousPayload, ...$previousPublic], $managedKeys);
        $newManaged = array_intersect_key($payload, $managedKeys);

        ksort($previousManaged);
        ksort($newManaged);

        if ($existing instanceof Credential && $previousManaged === $newManaged) {
            $this->loadCredential();

            Notification::make()
                ->title(__('cobros-filament::credentials.messages.unchanged'))
                ->info()
                ->send();

            return;
        }

        app(CredentialRepository::class)->upsert(
            siteId: $this->siteId,
            driver: $this->driver,
            environment: $this->environment,
            payload: $payload,
            public: $public,
        );

        $this->loadCredential();

        Notification::make()
            ->title(__('cobros-filament::credentials.messages.saved'))
            ->success()
            ->send();
    }

    /**
     * Prueba la conexión con el driver y muestra un mensaje saneado.
     */
    public function testConnection(): void
    {
        abort_unless(Permissions::testCredentials(Auth::user()), 403);

        $this->testMessage = null;
        $this->testOk = null;

        $this->assertValidSelection();

        $gateway = $this->gateway();

        if (! $gateway instanceof Gateway) {
            $this->testOk = false;
            $this->testMessage = (string) __('cobros-filament::credentials.messages.unknown_driver');

            return;
        }

        $credential = $this->resolveCredential();

        if (! $credential instanceof Credential) {
            $this->testOk = false;
            $this->testMessage = (string) __('cobros-filament::credentials.messages.no_credential');

            return;
        }

        try {
            app(GatewayThrottle::class)->hit((string) $credential->getAttribute('driver'), $this->siteId);
        } catch (CobrosException $exception) {
            $this->testOk = false;
            $this->testMessage = $this->sanitize($exception->getMessage());

            return;
        }

        /** @var array<string, mixed> $payload */
        $payload = (array) $credential->getAttribute('payload');
        /** @var array<string, mixed> $public */
        $public = (array) $credential->getAttribute('public_config');

        $missing = [];

        foreach ($gateway->credentialSchema() as $key => $definition) {
            $value = ($definition['secret'] ?? false) ? ($payload[$key] ?? null) : ($payload[$key] ?? $public[$key] ?? null);

            if (($definition['required'] ?? false) && blank($value)) {
                $missing[] = $key;
            }
        }

        if ($missing !== []) {
            $this->testOk = false;
            $this->testMessage = (string) __('cobros-filament::credentials.messages.missing_fields', [
                'fields' => implode(', ', $missing),
            ]);

            return;
        }

        $result = $gateway->healthCheck(new GatewayContext(
            tenantId: $this->siteId,
            environment: $this->environment,
            credentials: $payload,
            options: $public,
        ));

        $this->applyHealthCheck($result);
    }

    /**
     * Acciones de la cabecera de la página.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('volver')
                ->label(__('cobros-filament::credentials.actions.back'))
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->visible(fn (): bool => $this->chargesIndexUrl() !== null)
                ->url(fn (): string => $this->chargesIndexUrl() ?? ''),
            $this->deleteAction(),
        ];
    }

    /**
     * Eliminar es una acción de Filament con confirmación **validada en el
     * servidor** (S2): invocarla por Livewire sin pasar por el modal no borra
     * nada.
     */
    public function deleteAction(): Action
    {
        return Action::make('deleteCredential')
            ->label(__('cobros-filament::credentials.actions.delete'))
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('cobros-filament::credentials.actions.delete'))
            ->modalDescription(__('cobros-filament::credentials.confirm_delete'))
            ->modalSubmitActionLabel(__('cobros-filament::credentials.actions.delete'))
            ->visible(fn (): bool => Permissions::deleteCredentials(Auth::user()) && $this->resolveCredential() instanceof Credential)
            ->authorize(fn (): bool => Permissions::deleteCredentials(Auth::user()))
            ->action(function (): void {
                $this->assertValidSelection();

                $credential = $this->resolveCredential();

                if (! $credential instanceof Credential) {
                    $this->notifyError(__('cobros-filament::credentials.messages.no_credential'));

                    return;
                }

                app(CredentialRepository::class)->delete($credential);

                $this->loadCredential();

                Notification::make()
                    ->title(__('cobros-filament::credentials.messages.deleted'))
                    ->success()
                    ->send();
            });
    }

    private function resolveCredential(): ?Credential
    {
        if ($this->siteId === null) {
            return null;
        }

        return app(CredentialRepository::class)->find($this->siteId, $this->driver, $this->environment);
    }

    private function gateway(): ?Gateway
    {
        try {
            return Cobros::driver($this->driver);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, string>
     */
    private function driverOptions(): array
    {
        $drivers = (array) config('cobros-filament.drivers', ['baneco' => null, 'fake' => null]);

        $options = [];

        foreach ($drivers as $driver => $label) {
            // El banco falso no se ofrece fuera de local/testing (S3): evita
            // ofrecer un cobro que marcaría pagos sin dinero real.
            if ($driver === 'fake' && ! QrChargeAvailability::fakeDriverAllowed()) {
                continue;
            }

            $options[(string) $driver] = is_string($label)
                ? $label
                : (string) __('cobros-filament::credentials.drivers.'.$driver);
        }

        return $options;
    }

    /**
     * Valida sede, banco y ambiente antes de cualquier lectura o escritura (S1).
     *
     * Los tres son propiedades públicas de Livewire y el navegador puede
     * enviarlas alteradas; no se confía en ellas.
     */
    private function assertValidSelection(): void
    {
        $siteOptions = app(SiteContext::class)->options();
        $environment = $this->environment;

        if ($this->siteId === null || ! array_key_exists($this->siteId, $siteOptions)) {
            abort(422, (string) __('cobros-filament::credentials.messages.invalid_site'));
        }

        if (! array_key_exists($this->driver, $this->driverOptions())) {
            abort(422, (string) __('cobros-filament::credentials.messages.invalid_driver'));
        }

        if (! in_array($environment, ['production', 'sandbox'], true)) {
            abort(422, (string) __('cobros-filament::credentials.messages.invalid_environment'));
        }
    }

    private function chargesIndexUrl(): ?string
    {
        $plugin = Filament::getCurrentPanel()?->getPlugin('filament-cobros');

        return $plugin instanceof CobrosPlugin ? $plugin->getChargesIndexUrl() : null;
    }

    private function updatedByName(?Credential $credential): ?string
    {
        $id = $credential?->getAttribute('updated_by');

        if ($id === null) {
            return null;
        }

        return app(CredentialRepository::class)->actorName((int) $id);
    }

    /**
     * El texto del banco nunca llega al usuario: solo se aceptan mensajes que
     * no contengan credenciales ni respuestas crudas.
     */
    private function sanitize(?string $message): string
    {
        if (blank($message)) {
            return (string) __('cobros-filament::credentials.messages.test_error');
        }

        $clean = Str::of((string) $message)
            ->replaceMatches('/(password|secret|token|authorization)\s*[:=]\s*\S+/i', '$1: '.Redactor::MASK)
            ->toString();

        return Str::limit($clean, 300);
    }

    private function applyHealthCheck(HealthCheckResult $result): void
    {
        $this->testOk = $result->ok;
        $this->testMessage = $this->sanitize($result->message);

        Notification::make()
            ->title($result->ok
                ? __('cobros-filament::credentials.messages.test_ok')
                : __('cobros-filament::credentials.messages.test_failed'))
            ->body($this->testMessage)
            ->{$result->ok ? 'success' : 'danger'}()
            ->send();
    }

    private function notifyError(string $message): void
    {
        Notification::make()->title($message)->danger()->send();
    }

    /**
     * Formulario declarativo de la página (Filament 5).
     */
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('cobros-filament::credentials.sections.selection'))
                ->columns(3)
                ->schema([
                    Select::make('siteId')
                        ->label(__('cobros-filament::credentials.fields.site'))
                        ->options(fn (): array => app(SiteContext::class)->options())
                        ->required()
                        ->live(),
                    Select::make('driver')
                        ->label(__('cobros-filament::credentials.fields.driver'))
                        ->options(fn (): array => $this->driverOptions())
                        ->required()
                        ->live(),
                    Select::make('environment')
                        ->label(__('cobros-filament::credentials.fields.environment'))
                        ->options([
                            'production' => __('cobros-filament::credentials.environments.production'),
                            'sandbox' => __('cobros-filament::credentials.environments.sandbox'),
                        ])
                        ->required()
                        ->live(),
                ]),
        ]);
    }

    /**
     * Icono de la pantalla (usado por la vista).
     */
    public static function icon(): Heroicon
    {
        return CobrosPlugin::credentialsIcon();
    }
}
