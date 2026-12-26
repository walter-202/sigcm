<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\Patient;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class EmergencyAccessAction
{
    public static function make(): Action
    {
        return Action::make('accesoEmergencia')
            ->label(__('accesos.emergency'))
            ->color('danger')
            ->icon(Heroicon::OutlinedExclamationTriangle)
            ->visible(fn (Patient $record): bool => EmergencyAccess::allowed(Auth::user(), $record))
            ->modalDescription(__('accesos.warning', ['minutes' => EmergencyAccess::minutes()]))
            ->modalSubmitActionLabel(__('accesos.open'))
            ->schema([
                Textarea::make('reason')->label(__('accesos.reason'))->required()
                    ->mutateStateForValidationUsing(fn (?string $state): string => Str::squish((string) $state))
                    ->minLength(20)->maxLength(500)->helperText(__('accesos.help')),
            ])
            ->action(function (Patient $record, array $data): RedirectResponse {
                EmergencyAccess::grant(Auth::user(), $record, $data['reason']);

                return redirect()->route('sigcm.emergency.patient', $record);
            });
    }
}
