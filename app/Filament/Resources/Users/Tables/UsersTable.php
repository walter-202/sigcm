<?php

namespace App\Filament\Resources\Users\Tables;

use App\Actions\Users\RestablecerMfaUsuario;
use App\Enums\RoleLabel;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\Users\UserAssignmentGuard;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;

class UsersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label(__('sigcm.fields.id'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(__('sigcm.fields.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('email')
                    ->label(__('sigcm.fields.email'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('roles.name')
                    ->label(__('sigcm.fields.roles'))
                    ->badge()
                    ->color('primary')
                    ->formatStateUsing(fn (mixed $state): string => RoleLabel::labelFor(
                        is_array($state) ? (string) reset($state) : (string) $state
                    ))
                    ->placeholder('-'),
                TextColumn::make('doctor.full_name')
                    ->label(__('sigcm.fields.linked_doctor'))
                    ->placeholder('-'),
                IconColumn::make('is_active')
                    ->label(__('sigcm.fields.account_active'))
                    ->boolean()
                    ->sortable(),
                IconColumn::make('mfa_enabled')
                    ->label(__('sigcm.fields.mfa_enabled'))
                    ->state(fn (User $record): bool => $record->hasAppAuthenticationEnabled())
                    ->boolean(),
                TextColumn::make('created_at')
                    ->label(__('sigcm.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('id')
            ->filters([
                TernaryFilter::make('is_active')
                    ->label(__('sigcm.fields.account_active')),
                SelectFilter::make('roles')
                    ->label(__('sigcm.fields.roles'))
                    ->relationship('roles', 'name')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => RoleLabel::labelFor($record->name)),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                Action::make('alternarAcceso')
                    ->label(fn (User $record): string => $record->is_active
                        ? __('sigcm.users.actions.deactivate')
                        : __('sigcm.users.actions.activate'))
                    ->icon(fn (User $record): Heroicon => $record->is_active
                        ? Heroicon::OutlinedLockClosed
                        : Heroicon::OutlinedLockOpen)
                    ->color(fn (User $record): string => $record->is_active ? 'warning' : 'success')
                    ->requiresConfirmation()
                    ->visible(fn (User $record): bool => self::canToggleAccess($record))
                    ->authorize(fn (User $record): bool => self::canToggleAccess($record))
                    ->action(function (User $record): void {
                        $nextState = ! $record->is_active;

                        if (! UserAssignmentGuard::isSuperAdmin(Auth::user())) {
                            UserAssignmentGuard::assertCanSetActive($nextState);
                        }

                        $record->update(['is_active' => $nextState]);

                        Notification::make()
                            ->title($nextState
                                ? __('sigcm.users.actions.activated_ok')
                                : __('sigcm.users.actions.deactivated_ok'))
                            ->success()
                            ->send();
                    }),
                Action::make('restablecerContrasena')
                    ->label(__('sigcm.users.actions.reset_password'))
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->visible(fn (User $record): bool => UserResource::canEdit($record))
                    ->authorize(fn (User $record): bool => UserResource::canEdit($record))
                    ->schema([
                        TextInput::make('password')
                            ->label(__('sigcm.fields.new_password'))
                            ->password()
                            ->revealable()
                            ->confirmed()
                            ->minLength(8)
                            ->required(),
                        TextInput::make('password_confirmation')
                            ->label(__('sigcm.fields.password_confirmation'))
                            ->password()
                            ->revealable()
                            ->required(),
                    ])
                    ->action(function (User $record, array $data): void {
                        $record->update(['password' => $data['password']]);

                        Notification::make()
                            ->title(__('sigcm.users.actions.password_reset_ok'))
                            ->success()
                            ->send();
                    }),
                Action::make('restablecerMfa')
                    ->label(__('sigcm.users.actions.reset_mfa'))
                    ->icon(Heroicon::OutlinedShieldExclamation)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('sigcm.users.actions.reset_mfa_heading'))
                    ->modalDescription(__('sigcm.users.actions.reset_mfa_description'))
                    ->visible(fn (User $record): bool => UserAssignmentGuard::isSuperAdmin(Auth::user())
                        && $record->id !== Auth::id()
                        && $record->hasAppAuthenticationEnabled())
                    ->authorize(fn (User $record): bool => UserAssignmentGuard::isSuperAdmin(Auth::user())
                        && $record->id !== Auth::id()
                        && $record->hasAppAuthenticationEnabled())
                    ->schema([
                        Textarea::make('reason')
                            ->label(__('sigcm.fields.mfa_reset_reason'))
                            ->required()
                            ->minLength(5)
                            ->maxLength(500)
                            ->rows(3),
                    ])
                    ->action(function (User $record, array $data): void {
                        $actor = Auth::user();

                        if (! $actor instanceof User) {
                            return;
                        }

                        app(RestablecerMfaUsuario::class)($record, $actor, (string) $data['reason']);

                        Notification::make()
                            ->title(__('sigcm.users.actions.reset_mfa_ok'))
                            ->success()
                            ->send();
                    }),
            ]);
    }

    private static function canToggleAccess(User $record): bool
    {
        $actor = Auth::user();

        if (! $actor instanceof User || $record->id === $actor->getKey()) {
            return false;
        }

        if (! $actor->can('update', $record)) {
            return false;
        }

        // Desactivar una cuenta está reservado a `super_admin` (UserAssignmentGuard).
        return ! $record->is_active || UserAssignmentGuard::isSuperAdmin($actor);
    }
}
