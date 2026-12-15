<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Http\Middleware\EnsureRoleMultiFactorAuthenticationIsEnabled;
use App\Models\User;
use App\Support\Settings\SettingsReader;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Pages\SetUpRequiredMultiFactorAuthentication;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;

/**
 * Pantalla de configuración de MFA con opción configurable de posponer por sesión.
 */
class SetUpMultiFactorAuthenticationPage extends SetUpRequiredMultiFactorAuthentication
{
    /**
     * @return array<Action>
     */
    public function getFooterActions(): array
    {
        return [
            $this->getContinueAction(),
            $this->getDeferAction(),
        ];
    }

    public function getDeferAction(): Action
    {
        return Action::make('deferMfa')
            ->label(__('ajustes.security.defer_mfa_action'))
            ->color('gray')
            ->outlined()
            ->visible(fn (): bool => ! $this->isEnabled() && app(SettingsReader::class)->allowMfaDeferral())
            ->action(function (): mixed {
                $user = Filament::auth()->user();

                if (! $user instanceof User || ! app(SettingsReader::class)->allowMfaDeferral()) {
                    return null;
                }

                session([EnsureRoleMultiFactorAuthenticationIsEnabled::DEFERRED_SESSION_KEY => (int) $user->getKey()]);

                Notification::make()
                    ->title(__('ajustes.security.defer_mfa_notice'))
                    ->warning()
                    ->send();

                return redirect()->intended(Filament::getUrl());
            });
    }
}
