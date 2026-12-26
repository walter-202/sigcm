<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\NavigationGroup;
use App\Models\AccessEvent;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Lang;

final class AccesosClinicos extends Page implements HasTable
{
    use InteractsWithTable;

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

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                abort_unless(static::canAccess(), 403);

                return AccessEvent::query()->with(['actor:id,name', 'site:id,name']);
            })
            ->defaultSort('id', 'desc')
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
