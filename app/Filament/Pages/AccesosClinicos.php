<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\AccessEvent;
use App\Support\Sites\ClinicTimezone;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\PaginationMode;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator as PaginatorContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Validation\ValidationException;

final class AccesosClinicos extends Page implements HasTable
{
    use InteractsWithTable {
        applyTableFilters as private applyCheckedFilters;
        paginateTableQuery as private paginateAllMonths;
    }

    public bool $showAccessTotal = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected string $view = 'filament.pages.accesos-clinicos';

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::Security;
    }

    public static function getNavigationLabel(): string
    {
        return __('accesos.title');
    }

    public function getTitle(): string
    {
        return self::getNavigationLabel();
    }

    public static function canAccess(): bool
    {
        return Auth::user()?->can('viewAny', AccessEvent::class) ?? false;
    }

    public function applyTableFilters(): void
    {
        // Filament copia los filtros diferidos sin validar el formulario por defecto.
        $from = 'tableDeferredFilters.occurred_at.desde';
        $until = 'tableDeferredFilters.occurred_at.hasta';
        $rules = ['nullable', 'date_format:Y-m-d,Y-m-d H:i:s'];
        try {
            $this->validate([
                $from => $rules,
                $until => filled($this->tableDeferredFilters['occurred_at']['desde'] ?? null)
                    ? [...$rules, 'after_or_equal:'.$from] : $rules,
            ], [
                $until.'.after_or_equal' => __('accesos.invalid_range'),
            ]);
        } catch (ValidationException $exception) {
            Notification::make()->warning()->title($exception->validator->errors()->first())->send();
            throw $exception;
        }
        $this->applyCheckedFilters();
    }

    private function hasAccessCriteria(): bool
    {
        return filled($this->getTableSearch()) || $this->getTable()->isFiltered();
    }

    /**
     * @param  Builder<AccessEvent>  $query
     * @return PaginatorContract<int,AccessEvent>|CursorPaginator<int,AccessEvent>
     */
    protected function paginateTableQuery(Builder $query): PaginatorContract|CursorPaginator
    {
        $perPage = $this->getTableRecordsPerPage();
        if ($this->getTable()->getPaginationMode() !== PaginationMode::Simple
            || (int) $this->getTablePage() !== 1 || ! is_numeric($perPage)) {
            return $this->paginateAllMonths($query);
        }

        // El registro global conserva todos los ID. La fecha puede venir fuera
        // de orden, incluso en la fila extra usada para habilitar «Siguiente».
        $limit = (int) $perPage + 1;
        $ids = DB::table('access_event_ids')->orderByDesc('id')->limit($limit)->pluck('id')->all();
        $end = CarbonImmutable::now(ClinicTimezone::DEFAULT)->startOfMonth()->addMonth();
        $recent = (clone $query)
            ->where('occurred_at', '>=', $end->subMonths(6)->toIso8601String())
            ->where('occurred_at', '<', $end->toIso8601String())
            ->limit($limit)->get();

        if ($recent->modelKeys() !== $ids) {
            return $this->paginateAllMonths($query);
        }

        return new Paginator($recent, (int) $perPage, 1, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => $this->getTablePaginationPageName(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                abort_unless(static::canAccess(), 403);

                return AccessEvent::query()->with(['actor:id,name', 'site:id,name']);
            })
            ->defaultSort('id', 'desc')
            // El recuento global abarca todas las particiones. Con filtros se mantiene el total exacto.
            ->paginationMode(fn (): PaginationMode => $this->showAccessTotal || $this->hasAccessCriteria()
                ? PaginationMode::Default : PaginationMode::Simple)
            ->headerActions([
                Action::make('toggleAccessTotal')
                    ->label(fn (): string => __($this->showAccessTotal ? 'accesos.hide_total' : 'accesos.show_total'))
                    ->color('gray')
                    ->visible(fn (): bool => ! $this->hasAccessCriteria())
                    ->action(function (): void {
                        $this->showAccessTotal = ! $this->showAccessTotal;
                    }),
            ])
            ->columns([
                TextColumn::make('occurred_at')->label(__('sigcm.fields.date'))->dateTime('d/m/Y H:i:s'),
                TextColumn::make('actor.name')->label(__('accesos.actor'))->searchable(),
                TextColumn::make('actor_roles')->label(__('accesos.roles')),
                TextColumn::make('site.name')->label(__('accesos.site'))->placeholder(__('accesos.all')),
                TextColumn::make('patient_id')->label(__('accesos.patient')),
                TextColumn::make('action')->label(__('accesos.action'))->badge()
                    ->formatStateUsing(fn (string $state): string => __("accesos.actions.{$state}")),
                IconColumn::make('emergency')->label(__('accesos.emergency'))->boolean(),
                TextColumn::make('reason')->label(__('accesos.reason'))->wrap()->toggleable(),
                TextColumn::make('expires_at')->label(__('accesos.expires'))->dateTime('d/m/Y H:i:s')->toggleable(true, true),
                TextColumn::make('ip_address')->label(__('accesos.ip'))->toggleable(true, true),
                TextColumn::make('user_agent')->label(__('accesos.agent'))->wrap()->toggleable(true, true),
                TextColumn::make('resource')->label(__('accesos.resource'))
                    ->formatStateUsing(fn (string $state): string => Lang::has("sigcm.audit.entities.{$state}")
                        ? __("sigcm.audit.entities.{$state}") : $state),
                TextColumn::make('record_id')->label(__('accesos.record'))->placeholder(__('accesos.list')),
            ])
            ->filters([
                TernaryFilter::make('emergency')->label(__('accesos.emergency')),
                SelectFilter::make('action')->label(__('accesos.action'))->options(__('accesos.actions')),
                SelectFilter::make('site_id')->label(__('accesos.site'))->relationship('site', 'name'),
                Filter::make('occurred_at')
                    ->label(__('sigcm.fields.date_range'))
                    ->schema([
                        DatePicker::make('desde')->closeOnDateSelection()->label(__('sigcm.fields.from_date')),
                        DatePicker::make('hasta')->closeOnDateSelection()->label(__('sigcm.fields.until_date')),
                    ])
                    ->indicateUsing(function (array $data): array {
                        $labels = [];
                        if (filled($data['desde'] ?? null)) {
                            $labels['desde'] = __('sigcm.fields.from_date').' '.CarbonImmutable::parse($data['desde'])->format('d/m/Y');
                        }
                        if (filled($data['hasta'] ?? null)) {
                            $labels['hasta'] = __('sigcm.fields.until_date').' '.CarbonImmutable::parse($data['hasta'])->format('d/m/Y');
                        }

                        return $labels;
                    })
                    ->query(function (Builder $query, array $data): Builder {
                        // Límites locales y columna sin cast para descartar meses ajenos.
                        if (filled($data['desde'] ?? null)) {
                            $query->where('occurred_at', '>=', CarbonImmutable::parse($data['desde'], ClinicTimezone::DEFAULT)
                                ->startOfDay()->toIso8601String());
                        }
                        if (filled($data['hasta'] ?? null)) {
                            $query->where('occurred_at', '<', CarbonImmutable::parse($data['hasta'], ClinicTimezone::DEFAULT)
                                ->startOfDay()->addDay()->toIso8601String());
                        }

                        return $query;
                    }),
                Filter::make('patient')->schema([
                    TextInput::make('patient_id')->label(__('accesos.patient'))->integer()->minValue(1),
                ])->indicateUsing(fn (array $data): ?string => filled($data['patient_id'] ?? null)
                    ? __('accesos.patient').' #'.(int) $data['patient_id'] : null)
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        filled($data['patient_id'] ?? null),
                        fn (Builder $query): Builder => $query->where('patient_id', (int) $data['patient_id']),
                    )),
            ]);
    }
}
