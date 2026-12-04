<?php

declare(strict_types=1);

namespace App\Filament\Resources\Services\RelationManagers;

use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Users\UserAssignmentGuard;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * Precios del servicio por sede y vigencia (#37).
 *
 * Un precio con cobros asociados no se edita: se cierra su vigencia y se crea
 * uno nuevo. La restricción EXCLUDE de la base impide solapamientos.
 */
class PricesRelationManager extends RelationManager
{
    protected static string $relationship = 'prices';

    protected static ?string $title = null;

    protected static ?string $modelLabel = null;

    public static function getModelLabel(): string
    {
        return __('servicios.prices.model_label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('servicios.prices.model_label_plural');
    }

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('servicios.section_prices');
    }

    public function form(Schema $schema): Schema
    {
        $actor = auth()->user();
        $isSuperAdmin = UserAssignmentGuard::isSuperAdmin($actor);
        $assignableSiteIds = UserAssignmentGuard::assignableSiteIds($actor);

        return $schema
            ->components([
                Select::make('site_id')
                    ->label(__('servicios.fields.site'))
                    // El administrador de sede solo ve y puede elegir su sede: el
                    // precio base (sin sede) es global y queda fuera de su alcance.
                    ->options(fn (): array => Site::query()
                        ->whereIn('id', $assignableSiteIds === [] ? [-1] : $assignableSiteIds)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
                    ->placeholder($isSuperAdmin ? __('servicios.prices.all_sites') : null)
                    ->nullable($isSuperAdmin)
                    ->required(! $isSuperAdmin)
                    ->default(! $isSuperAdmin && count($assignableSiteIds) === 1 ? $assignableSiteIds[0] : null),
                TextInput::make('price')
                    ->label(__('servicios.fields.price'))
                    ->numeric()
                    ->prefix('Bs')
                    ->step('0.01')
                    ->minValue(0.01)
                    ->required(),
                DatePicker::make('valid_from')
                    ->label(__('servicios.fields.valid_from'))
                    ->default(fn (): Carbon => Carbon::today())
                    ->required(),
                DatePicker::make('valid_to')
                    ->label(__('servicios.fields.valid_to'))
                    ->placeholder(__('servicios.prices.open_ended'))
                    ->afterOrEqual('valid_from'),
            ]);
    }

    public function table(Table $table): Table
    {
        $actor = auth()->user();
        $isSuperAdmin = UserAssignmentGuard::isSuperAdmin($actor);
        $assignableSiteIds = UserAssignmentGuard::assignableSiteIds($actor);

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $isSuperAdmin
                ? $query
                : $query->whereIn('site_id', $assignableSiteIds === [] ? [-1] : $assignableSiteIds))
            ->columns([
                TextColumn::make('site.name')
                    ->label(__('servicios.fields.site'))
                    ->placeholder(__('servicios.prices.all_sites')),
                TextColumn::make('price')
                    ->label(__('servicios.fields.price'))
                    ->formatStateUsing(fn (ServicePrice $record): string => $record->formatted())
                    ->badge()
                    ->color('success'),
                TextColumn::make('valid_from')
                    ->label(__('servicios.fields.valid_from'))
                    ->date()
                    ->sortable(),
                TextColumn::make('valid_to')
                    ->label(__('servicios.fields.valid_to'))
                    ->date()
                    ->placeholder(__('servicios.prices.open_ended')),
            ])
            ->emptyStateHeading(__('servicios.prices.empty'))
            ->emptyStateDescription(__('servicios.prices.empty_description'))
            ->defaultSort('valid_from', 'desc')
            ->headerActions([
                CreateAction::make()
                    ->label(__('servicios.prices.add'))
                    ->mutateDataUsing(function (array $data): array {
                        $data['currency'] = 'BOB';

                        // Un administrador de sede no puede publicar el precio
                        // base ni el de otra sede aunque manipule el payload.
                        UserAssignmentGuard::assertSiteAssignable(auth()->user(), $data['site_id'] ?? null);

                        return $data;
                    })
                    ->action(function (array $data, CreateAction $action, RelationManager $livewire): void {
                        try {
                            /** @var Service $service */
                            $service = $livewire->getOwnerRecord();
                            $service->prices()->create($data);
                        } catch (QueryException $exception) {
                            // El EXCLUDE de vigencias sale como 500 si no se traduce.
                            $message = str_contains($exception->getMessage(), 'ex_service_prices_no_overlap')
                                ? __('servicios.messages.overlap')
                                : app(PostgresErrorTranslator::class)->message($exception);

                            Notification::make()
                                ->title($message)
                                ->danger()
                                ->send();

                            $action->halt();
                        }
                    }),
            ])
            ->recordActions([
                EditAction::make()
                    ->visible(fn (ServicePrice $record): bool => ! $record->hasCharges()),
                DeleteAction::make()
                    ->visible(fn (ServicePrice $record): bool => ! $record->hasCharges()),
            ]);
    }
}
