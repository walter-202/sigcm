<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Configuracion\Pages;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Models\ConsentTemplate;
use App\Policies\ConsentTemplatePolicy;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;

final class ConsentTemplates extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.clusters.configuracion.pages.consent-templates';

    protected static ?string $cluster = ConfiguracionCluster::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    public static function canAccess(): bool
    {
        return ConfiguracionCluster::canAccess() && app(ConsentTemplatePolicy::class)->create(Auth::user());
    }

    public static function getNavigationLabel(): string
    {
        return __('consent_ui.templates');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public function getSubheading(): string
    {
        return __('consent_ui.guide');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                abort_unless(self::canAccess(), 403);

                return ConsentTemplate::query();
            })
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('code')->label(__('consent_ui.code'))->searchable(),
                TextColumn::make('version')->label(__('consent_ui.version')),
                TextColumn::make('title')->label(__('consent_ui.title'))->searchable()->wrap(),
                TextColumn::make('consent_type')->label(__('consent_ui.type'))
                    ->formatStateUsing(fn (string $state): string => __("consents.types.$state")),
                TextColumn::make('is_active')->label(__('consent_ui.status'))->badge()
                    ->formatStateUsing(fn (bool $state): string => __($state ? 'consent_ui.active' : 'consent_ui.retired')),
            ])
            ->headerActions([
                Action::make('publishVersion')->label(__('consent_ui.new'))
                    ->schema([
                        TextInput::make('code')->label(__('consent_ui.code'))->required()->alphaDash()->maxLength(60),
                        TextInput::make('version')->label(__('consent_ui.version'))->required()->integer()->minValue(1)->maxValue(2147483647),
                        Select::make('consent_type')->label(__('consent_ui.type'))->required()->options(__('consents.types')),
                        TextInput::make('title')->label(__('consent_ui.title'))->required()->maxLength(180),
                        Textarea::make('body')->label(__('consent_ui.body'))->required()->rows(10)->maxLength(50000),
                    ])->action(function (array $data, Action $action): void {
                        abort_unless(self::canAccess(), 403);
                        try {
                            ConsentTemplate::create([...$data, 'is_active' => true]);
                        } catch (UniqueConstraintViolationException) {
                            Notification::make()->danger()->title(__('consent_ui.duplicate'))->send();
                            $action->halt();
                        }
                        Notification::make()->success()->title(__('consent_ui.published'))->send();
                    }),
            ])
            ->recordActions([
                Action::make('reviewVersion')->label(__('consent_ui.detail'))->modalSubmitAction(false)
                    ->modalDescription(fn (ConsentTemplate $record): string => $record->body),
                Action::make('retireVersion')->label(__('consent_ui.retire'))->color('warning')
                    ->visible(fn (ConsentTemplate $record): bool => $record->is_active)
                    ->requiresConfirmation()->action(function (ConsentTemplate $record): void {
                        abort_unless(self::canAccess() && app(ConsentTemplatePolicy::class)->update(Auth::user(), $record), 403);
                        $record->update(['is_active' => false]);
                    }),
            ]);
    }
}
