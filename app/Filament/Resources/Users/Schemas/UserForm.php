<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Enums\RoleLabel;
use App\Models\Doctor;
use App\Models\User;
use App\Support\Users\UserAssignmentGuard;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Spatie\Permission\Models\Role;

class UserForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('sigcm.users.sections.account'))
                    ->description(__('sigcm.users.sections.account_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(12)
                            ->schema([
                                TextInput::make('name')
                                    ->label(__('sigcm.fields.name'))
                                    ->required()
                                    ->maxLength(255)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                TextInput::make('email')
                                    ->label(__('sigcm.fields.email'))
                                    ->email()
                                    ->required()
                                    ->unique(ignoreRecord: true)
                                    ->maxLength(255)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                Select::make('roles')
                                    ->label(__('sigcm.fields.roles'))
                                    ->relationship(
                                        'roles',
                                        'name',
                                        // El selector solo ofrece lo que el actor
                                        // puede conceder; el servidor vuelve a
                                        // validarlo en las páginas.
                                        modifyQueryUsing: fn ($query) => $query->whereIn(
                                            'name',
                                            UserAssignmentGuard::assignableRoleNames(auth()->user()),
                                        ),
                                    )
                                    ->getOptionLabelFromRecordUsing(fn (Role $record): string => RoleLabel::labelFor($record->name))
                                    ->multiple()
                                    ->preload()
                                    ->searchable()
                                    ->required()
                                    ->disabled(fn (?User $record): bool => ! self::canEditAssignments($record))
                                    // Las asignaciones se guardan en las páginas desde
                                    // el estado ya validado (no desde el selector).
                                    ->dehydrated(fn (string $operation): bool => false)
                                    ->saveRelationshipsUsing(fn (): null => null)
                                    ->columnSpan(['default' => 12, 'md' => 8]),
                                Toggle::make('is_active')
                                    ->label(__('sigcm.fields.account_active'))
                                    ->helperText(__('sigcm.users.helpers.active_panel'))
                                    ->default(true)
                                    ->inline(false)
                                    ->required()
                                    // Un administrador de sede no desactiva
                                    // cuentas (ni la suya): deja la sede sin
                                    // personal.
                                    ->disabled(fn (?User $record): bool => ! UserAssignmentGuard::isSuperAdmin(auth()->user()))
                                    ->dehydrated()
                                    ->columnSpan(['default' => 12, 'md' => 4]),
                            ]),
                    ]),

                Section::make(__('sigcm.users.sections.credentials'))
                    ->description(__('sigcm.users.sections.credentials_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(12)
                            ->schema([
                                TextInput::make('password')
                                    ->label(__('sigcm.fields.password'))
                                    ->password()
                                    ->revealable()
                                    ->confirmed()
                                    ->minLength(8)
                                    ->required(fn (string $operation): bool => $operation === 'create')
                                    ->helperText(fn (string $operation): ?string => $operation === 'edit' ? __('sigcm.users.helpers.password_edit') : null)
                                    ->dehydrated(fn (?string $state): bool => filled($state))
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                                TextInput::make('password_confirmation')
                                    ->label(__('sigcm.fields.password_confirmation'))
                                    ->password()
                                    ->revealable()
                                    ->required(fn (string $operation, Get $get): bool => $operation === 'create' || filled($get('password')))
                                    ->dehydrated(false)
                                    ->columnSpan(['default' => 12, 'md' => 6]),
                            ]),
                    ]),

                Section::make(__('sigcm.users.sections.doctor_link'))
                    ->description(__('sigcm.users.sections.doctor_link_desc'))
                    ->columnSpanFull()
                    ->schema([
                        Select::make('site_ids')
                            ->label(__('sigcm.fields.sites'))
                            ->helperText(__('sigcm.users.helpers.sites'))
                            // Solo las sedes del actor: mover a alguien a otra
                            // sede es sacarlo de su operación. La relación se
                            // conserva para que Filament guarde el pivote.
                            ->relationship(
                                'sites',
                                'name',
                                modifyQueryUsing: fn ($query) => $query->whereIn(
                                    'sites.id',
                                    UserAssignmentGuard::assignableSiteIds(auth()->user()) ?: [-1],
                                ),
                            )
                            ->multiple()
                            ->preload()
                            ->searchable()
                            ->required(fn (): bool => UserAssignmentGuard::isSiteAdmin(auth()->user()))
                            ->disabled(fn (?User $record): bool => ! self::canEditAssignments($record))
                            ->dehydrated(fn (string $operation): bool => false)
                            ->saveRelationshipsUsing(fn (): null => null)
                            ->columnSpan(['default' => 12, 'md' => 6]),
                        Select::make('linked_doctor_id')
                            ->label(__('sigcm.fields.linked_doctor'))
                            ->helperText(__('sigcm.users.helpers.doctor_link'))
                            ->options(fn (?User $record): array => Doctor::query()
                                ->where(function ($query) use ($record): void {
                                    $query->whereNull('user_id');
                                    if ($record !== null) {
                                        $query->orWhere('user_id', $record->id);
                                    }
                                })
                                ->orderBy('last_names')
                                ->get()
                                ->mapWithKeys(fn (Doctor $doctor): array => [
                                    $doctor->id => "{$doctor->full_name} · {$doctor->professional_license}",
                                ])
                                ->all())
                            ->default(fn (?User $record): ?int => $record?->doctor?->id)
                            ->afterStateHydrated(function (Select $component, ?User $record): void {
                                if ($record !== null && blank($component->getState())) {
                                    $component->state($record->doctor?->id);
                                }
                            })
                            ->searchable()
                            ->nullable()
                            ->dehydrated(false)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * ¿Se pueden editar rol y sede de esta cuenta?
     *
     * En alta siempre; en edición, nunca para la propia cuenta y solo dentro del
     * alcance del actor (un administrador de sede no toca cuentas ajenas a su
     * sede ni superadmins).
     */
    public static function canEditAssignments(?User $record): bool
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            return false;
        }

        if (UserAssignmentGuard::isSuperAdmin($actor)) {
            return true;
        }

        if (! UserAssignmentGuard::isSiteAdmin($actor)) {
            return false;
        }

        // Su propia cuenta: las asignaciones quedan en solo lectura.
        if ($record !== null && (int) $actor->getKey() === (int) $record->getKey()) {
            return false;
        }

        return $record === null || UserAssignmentGuard::canManageAccount($actor, $record);
    }
}
