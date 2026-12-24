<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use UnitEnum;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Filament\SiatFilamentPlugin;
use Walter\Cobros\Siat\Http\SiatClient;
use Walter\Cobros\Siat\Support\SiatCredentialRepository;

/**
 * Pantalla de administración de credenciales SIAT por sede y ambiente.
 *
 * El token delegado nunca vuelve al DOM ni al estado de Livewire: dejarlo vacío
 * conserva el valor cifrado ya almacenado.
 *
 * @property-read Schema $form
 */
class SiatCredentialsPage extends Page
{
    protected static ?string $slug = 'cobros/siat/credenciales';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static ?int $navigationSort = 31;

    protected string $view = 'cobros-siat-filament::pages.siat-credentials';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public bool $hasStoredToken = false;

    public ?string $cuisSummary = null;

    public ?string $cufdSummary = null;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::plugin()?->getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('cobros-siat-filament::messages.credentials.nav');
    }

    public function getTitle(): string|Htmlable
    {
        return __('cobros-siat-filament::messages.credentials.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('cobros-siat-filament::messages.credentials.subtitle');
    }

    public static function canAccess(): bool
    {
        $plugin = self::plugin();

        return $plugin instanceof SiatFilamentPlugin
            ? $plugin->canManageCredentials(Auth::user())
            : Auth::user() !== null;
    }

    public function mount(): void
    {
        $siteId = self::plugin()?->resolveCurrentSiteId();
        $siteOptions = self::plugin()?->resolveSiteOptions() ?? [];

        if ($siteId === null && $siteOptions !== []) {
            $siteId = (int) array_key_first($siteOptions);
        }

        $environment = (string) config('cobros-siat.default_environment', 'pilot');

        $this->fillForContext($siteId, $environment);
    }

    public function form(Schema $schema): Schema
    {
        $siteOptions = self::plugin()?->resolveSiteOptions() ?? [];

        return $schema
            ->components([
                Section::make(__('cobros-siat-filament::messages.credentials.sections.context'))
                    ->columns(3)
                    ->schema([
                        Select::make('site_id')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.site_id'))
                            ->options($siteOptions)
                            ->visible($siteOptions !== [])
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->reloadContext();
                            }),
                        Select::make('environment')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.environment'))
                            ->options([
                                'pilot' => __('cobros-siat-filament::messages.credentials.environments.pilot'),
                                'production' => __('cobros-siat-filament::messages.credentials.environments.production'),
                            ])
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->reloadContext();
                            }),
                        TextInput::make('base_url')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.base_url'))
                            ->url()
                            ->required(),
                    ]),
                Section::make(__('cobros-siat-filament::messages.credentials.sections.issuer'))
                    ->columns(3)
                    ->schema([
                        TextInput::make('nit')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.nit'))
                            ->numeric()
                            ->required(),
                        TextInput::make('razon_social')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.razon_social'))
                            ->required(),
                        TextInput::make('municipio')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.municipio'))
                            ->required(),
                        TextInput::make('codigo_sistema')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.codigo_sistema'))
                            ->required(),
                        TextInput::make('sucursal')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.sucursal'))
                            ->numeric()
                            ->default(0)
                            ->required(),
                        TextInput::make('punto_venta')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.punto_venta'))
                            ->numeric()
                            ->default(0)
                            ->required(),
                    ]),
                Section::make(__('cobros-siat-filament::messages.credentials.sections.catalog'))
                    ->columns(3)
                    ->schema([
                        Select::make('sector')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.sector'))
                            ->options([
                                SiatSector::CompraVenta->value => SiatSector::CompraVenta->label(),
                                SiatSector::HospitalesClinicas->value => SiatSector::HospitalesClinicas->label(),
                            ])
                            ->required(),
                        TextInput::make('actividad_economica')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.actividad_economica'))
                            ->required(),
                        TextInput::make('codigo_producto_sin')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.codigo_producto_sin'))
                            ->required(),
                        TextInput::make('codigo_producto')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.codigo_producto'))
                            ->required(),
                        TextInput::make('unidad_medida')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.unidad_medida'))
                            ->numeric()
                            ->default(58)
                            ->required(),
                        Select::make('ambiente')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.ambiente'))
                            ->options([
                                SiatCredentials::AMBIENTE_PILOTO => '2 — Piloto',
                                SiatCredentials::AMBIENTE_PRODUCCION => '1 — Producción',
                            ])
                            ->required(),
                        Textarea::make('leyenda')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.leyenda'))
                            ->rows(2)
                            ->columnSpanFull()
                            ->required(),
                    ]),
                Section::make(__('cobros-siat-filament::messages.credentials.sections.secret'))
                    ->schema([
                        TextInput::make('token')
                            ->label(__('cobros-siat-filament::messages.credentials.fields.token'))
                            ->password()
                            ->revealable()
                            ->helperText(__('cobros-siat-filament::messages.credentials.fields.token_helper')),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();
        $siteId = isset($state['site_id']) && is_numeric($state['site_id']) ? (int) $state['site_id'] : null;
        $environment = (string) ($state['environment'] ?? 'pilot');

        $repository = app(SiatCredentialRepository::class);
        $existing = $repository->forTenant($siteId, $environment);

        $writtenToken = trim((string) ($state['token'] ?? ''));
        $token = $writtenToken !== '' ? $writtenToken : $existing->token;

        $sector = SiatSector::tryFrom((int) ($state['sector'] ?? SiatSector::CompraVenta->value))
            ?? SiatSector::CompraVenta;

        $credentials = new SiatCredentials(
            baseUrl: rtrim(trim((string) ($state['base_url'] ?? SiatCredentials::defaultBaseUrl())), '/'),
            token: $token,
            nit: (int) ($state['nit'] ?? 0),
            codigoSistema: trim((string) ($state['codigo_sistema'] ?? '')),
            modalidad: SiatCredentials::MODALIDAD_COMPUTARIZADA,
            ambiente: (int) ($state['ambiente'] ?? SiatCredentials::AMBIENTE_PILOTO),
            sucursal: (int) ($state['sucursal'] ?? 0),
            puntoVenta: (int) ($state['punto_venta'] ?? 0),
            razonSocial: trim((string) ($state['razon_social'] ?? '')),
            municipio: trim((string) ($state['municipio'] ?? '')),
            actividadEconomica: trim((string) ($state['actividad_economica'] ?? '')),
            codigoProductoSin: trim((string) ($state['codigo_producto_sin'] ?? '')),
            codigoProducto: trim((string) ($state['codigo_producto'] ?? 'SERVICIO')),
            unidadMedida: (int) ($state['unidad_medida'] ?? 58),
            leyenda: trim((string) ($state['leyenda'] ?? '')),
            sector: $sector,
            cuis: $existing->cuis,
            cuisExpiresAt: $existing->cuisExpiresAt,
            cufd: $existing->cufd,
            cufdControl: $existing->cufdControl,
            cufdExpiresAt: $existing->cufdExpiresAt,
            cufdAddress: $existing->cufdAddress,
        );

        $userId = Auth::id();
        $repository->save($siteId, $credentials, $environment, is_numeric($userId) ? (int) $userId : null);

        $this->fillForContext($siteId, $environment);

        Notification::make()
            ->title(__('cobros-siat-filament::messages.credentials.messages.saved'))
            ->success()
            ->send();
    }

    public function syncCodes(): void
    {
        abort_unless(static::canAccess(), 403);

        $siteId = isset($this->data['site_id']) && is_numeric($this->data['site_id']) ? (int) $this->data['site_id'] : null;
        $environment = (string) ($this->data['environment'] ?? 'pilot');

        $repository = app(SiatCredentialRepository::class);
        $credentials = $repository->forTenant($siteId, $environment);

        if (! $credentials->isComplete()) {
            Notification::make()
                ->title(__('cobros-siat-filament::messages.credentials.messages.incomplete'))
                ->danger()
                ->send();

            return;
        }

        try {
            $client = new SiatClient($credentials);
            $cuis = $client->cuis();
            $cufd = $client->cufd($cuis['codigo']);

            $updated = $credentials->withCodes([
                'cuis' => $cuis['codigo'],
                'cuis_expires_at' => $cuis['fechaVigencia']->toIso8601String(),
                'cufd' => $cufd['codigo'],
                'cufd_control' => $cufd['codigoControl'],
                'cufd_expires_at' => $cufd['fechaVigencia']->toIso8601String(),
                'cufd_address' => $cufd['direccion'],
            ]);

            $userId = Auth::id();
            $repository->save($siteId, $updated, $environment, is_numeric($userId) ? (int) $userId : null);
            $this->fillForContext($siteId, $environment);

            Notification::make()
                ->title(__('cobros-siat-filament::messages.credentials.messages.codes_synced'))
                ->success()
                ->send();
        } catch (SiatException $exception) {
            Notification::make()
                ->title(__('cobros-siat-filament::messages.credentials.messages.codes_failed'))
                ->body($exception->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncCodes')
                ->label(__('cobros-siat-filament::messages.credentials.actions.sync_codes'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(fn () => $this->syncCodes()),
            Action::make('save')
                ->label(__('cobros-siat-filament::messages.credentials.actions.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->action(fn () => $this->save()),
        ];
    }

    private function reloadContext(): void
    {
        $siteId = isset($this->data['site_id']) && is_numeric($this->data['site_id']) ? (int) $this->data['site_id'] : null;
        $environment = (string) ($this->data['environment'] ?? 'pilot');

        $this->fillForContext($siteId, $environment);
    }

    private function fillForContext(?int $siteId, string $environment): void
    {
        $stored = app(SiatCredentialRepository::class)->forTenant($siteId, $environment);
        $this->hasStoredToken = $stored->token !== '';

        $this->cuisSummary = $stored->cuis !== null && $stored->cuisExpiresAt !== null
            ? (string) __('cobros-siat-filament::messages.credentials.messages.cuis_status', [
                'code' => $stored->cuis,
                'until' => $stored->cuisExpiresAt->format('d/m/Y H:i'),
            ])
            : null;

        $this->cufdSummary = $stored->cufd !== null && $stored->cufdExpiresAt !== null
            ? (string) __('cobros-siat-filament::messages.credentials.messages.cufd_status', [
                'code' => substr($stored->cufd, 0, 14).'…',
                'until' => $stored->cufdExpiresAt->format('d/m/Y H:i'),
            ])
            : null;

        $this->form->fill([
            'site_id' => $siteId,
            'environment' => $environment,
            'base_url' => $stored->baseUrl,
            'nit' => $stored->nit > 0 ? $stored->nit : null,
            'codigo_sistema' => $stored->codigoSistema,
            'ambiente' => $stored->ambiente > 0 ? $stored->ambiente : SiatCredentials::AMBIENTE_PILOTO,
            'sucursal' => $stored->sucursal,
            'punto_venta' => $stored->puntoVenta,
            'razon_social' => $stored->razonSocial,
            'municipio' => $stored->municipio,
            'sector' => $stored->sector->value,
            'actividad_economica' => $stored->actividadEconomica,
            'codigo_producto_sin' => $stored->codigoProductoSin,
            'codigo_producto' => $stored->codigoProducto,
            'unidad_medida' => $stored->unidadMedida,
            'leyenda' => $stored->leyenda,
            'token' => null,
        ]);
    }

    private static function plugin(): ?SiatFilamentPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-cobros-siat')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-cobros-siat');

        return $plugin instanceof SiatFilamentPlugin ? $plugin : null;
    }
}
