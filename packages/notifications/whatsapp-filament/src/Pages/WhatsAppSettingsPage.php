<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Filament\Pages;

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
use Walter\WhatsApp\Data\WhatsAppCredentials;
use Walter\WhatsApp\Data\WhatsAppMessage;
use Walter\WhatsApp\Exceptions\WhatsAppException;
use Walter\WhatsApp\Filament\WhatsAppFilamentPlugin;
use Walter\WhatsApp\Http\WhatsAppClient;
use Walter\WhatsApp\Support\WhatsAppCredentialRepository;

/**
 * Pantalla de administración de credenciales WhatsApp Cloud API por sede.
 *
 * @property-read Schema $form
 */
class WhatsAppSettingsPage extends Page
{
    protected static ?string $slug = 'notificaciones/whatsapp';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?int $navigationSort = 40;

    protected string $view = 'whatsapp-filament::pages.settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public bool $hasStoredToken = false;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return self::plugin()?->getNavigationGroup();
    }

    public static function getNavigationLabel(): string
    {
        return (string) __('whatsapp-filament::messages.nav');
    }

    public function getTitle(): string|Htmlable
    {
        return __('whatsapp-filament::messages.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('whatsapp-filament::messages.subtitle');
    }

    public static function canAccess(): bool
    {
        $plugin = self::plugin();

        return $plugin instanceof WhatsAppFilamentPlugin
            ? $plugin->canManage(Auth::user())
            : Auth::user() !== null;
    }

    public function mount(): void
    {
        $siteId = self::plugin()?->resolveCurrentSiteId();
        $siteOptions = self::plugin()?->resolveSiteOptions() ?? [];

        if ($siteId === null && $siteOptions !== []) {
            $siteId = (int) array_key_first($siteOptions);
        }

        $this->fillForSite($siteId);
    }

    public function form(Schema $schema): Schema
    {
        $siteOptions = self::plugin()?->resolveSiteOptions() ?? [];

        return $schema
            ->components([
                Section::make(__('whatsapp-filament::messages.sections.context'))
                    ->columns(2)
                    ->schema([
                        Select::make('site_id')
                            ->label(__('whatsapp-filament::messages.fields.site_id'))
                            ->options($siteOptions)
                            ->visible($siteOptions !== [])
                            ->live()
                            ->afterStateUpdated(function (): void {
                                $this->reloadSite();
                            }),
                        TextInput::make('phone_number_id')
                            ->label(__('whatsapp-filament::messages.fields.phone_number_id'))
                            ->required(),
                        TextInput::make('graph_base_url')
                            ->label(__('whatsapp-filament::messages.fields.graph_base_url'))
                            ->url()
                            ->required(),
                        TextInput::make('graph_version')
                            ->label(__('whatsapp-filament::messages.fields.graph_version'))
                            ->required(),
                    ]),
                Section::make(__('whatsapp-filament::messages.sections.template'))
                    ->columns(2)
                    ->schema([
                        TextInput::make('default_template_name')
                            ->label(__('whatsapp-filament::messages.fields.default_template_name')),
                        TextInput::make('default_template_language')
                            ->label(__('whatsapp-filament::messages.fields.default_template_language'))
                            ->default('es')
                            ->required(),
                    ]),
                Section::make(__('whatsapp-filament::messages.sections.secret'))
                    ->schema([
                        TextInput::make('token')
                            ->label(__('whatsapp-filament::messages.fields.token'))
                            ->password()
                            ->revealable()
                            ->helperText(__('whatsapp-filament::messages.fields.token_helper')),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        $state = $this->form->getState();
        $siteId = isset($state['site_id']) && is_numeric($state['site_id']) ? (int) $state['site_id'] : null;

        $repository = app(WhatsAppCredentialRepository::class);
        $existing = $repository->forTenant($siteId);

        $writtenToken = trim((string) ($state['token'] ?? ''));
        $token = $writtenToken !== '' ? $writtenToken : $existing->token;

        $template = trim((string) ($state['default_template_name'] ?? ''));

        $credentials = new WhatsAppCredentials(
            token: $token,
            phoneNumberId: trim((string) ($state['phone_number_id'] ?? '')),
            graphBaseUrl: rtrim(trim((string) ($state['graph_base_url'] ?? WhatsAppCredentials::defaultGraphBaseUrl())), '/'),
            graphVersion: ltrim(trim((string) ($state['graph_version'] ?? WhatsAppCredentials::defaultGraphVersion())), 'v'),
            defaultTemplateName: $template !== '' ? $template : null,
            defaultTemplateLanguage: trim((string) ($state['default_template_language'] ?? 'es')) ?: 'es',
        );

        $userId = Auth::id();
        $repository->save($siteId, $credentials, is_numeric($userId) ? (int) $userId : null);
        $this->fillForSite($siteId);

        Notification::make()
            ->title(__('whatsapp-filament::messages.messages.saved'))
            ->success()
            ->send();
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('sendTest')
                ->label(__('whatsapp-filament::messages.actions.send_test'))
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('gray')
                ->schema([
                    TextInput::make('to')
                        ->label(__('whatsapp-filament::messages.fields.test_phone'))
                        ->required(),
                    Textarea::make('body')
                        ->label(__('whatsapp-filament::messages.fields.test_body'))
                        ->default('Prueba de conexión WhatsApp Cloud API.')
                        ->rows(2)
                        ->required(),
                ])
                ->action(function (array $data): void {
                    $siteId = isset($this->data['site_id']) && is_numeric($this->data['site_id'])
                        ? (int) $this->data['site_id']
                        : null;

                    $credentials = app(WhatsAppCredentialRepository::class)->forTenant($siteId);

                    if (! $credentials->isComplete()) {
                        Notification::make()
                            ->title(__('whatsapp-filament::messages.messages.incomplete'))
                            ->danger()
                            ->send();

                        return;
                    }

                    try {
                        $result = app(WhatsAppClient::class)->send(
                            $credentials,
                            WhatsAppMessage::text((string) $data['to'], (string) $data['body'], $siteId),
                        );

                        Notification::make()
                            ->title(__('whatsapp-filament::messages.messages.test_sent', [
                                'recipient' => $result->recipient,
                            ]))
                            ->success()
                            ->send();
                    } catch (WhatsAppException $exception) {
                        Notification::make()
                            ->title(__('whatsapp-filament::messages.messages.test_failed'))
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();
                    }
                }),
            Action::make('save')
                ->label(__('whatsapp-filament::messages.actions.save'))
                ->icon(Heroicon::OutlinedCheckCircle)
                ->action(fn () => $this->save()),
        ];
    }

    private function reloadSite(): void
    {
        $siteId = isset($this->data['site_id']) && is_numeric($this->data['site_id']) ? (int) $this->data['site_id'] : null;
        $this->fillForSite($siteId);
    }

    private function fillForSite(?int $siteId): void
    {
        $stored = app(WhatsAppCredentialRepository::class)->forTenant($siteId);
        $this->hasStoredToken = $stored->token !== '';

        $this->form->fill([
            'site_id' => $siteId,
            'phone_number_id' => $stored->phoneNumberId,
            'graph_base_url' => $stored->graphBaseUrl,
            'graph_version' => $stored->graphVersion,
            'default_template_name' => $stored->defaultTemplateName,
            'default_template_language' => $stored->defaultTemplateLanguage,
            'token' => null,
        ]);
    }

    private static function plugin(): ?WhatsAppFilamentPlugin
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasPlugin('filament-whatsapp')) {
            return null;
        }

        $plugin = $panel->getPlugin('filament-whatsapp');

        return $plugin instanceof WhatsAppFilamentPlugin ? $plugin : null;
    }
}
