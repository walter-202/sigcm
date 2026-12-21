<?php

declare(strict_types=1);

namespace App\Filament\Pages\Auth;

use App\Support\Security\LoginRateLimitAuditor;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Página de inicio de sesión con rate limit por usuario+IP y auditoría (#47).
 */
class LoginPage extends Login
{
    public const int MAX_ATTEMPTS = 5;

    public const int DECAY_SECONDS = 900;

    public function authenticate(): ?LoginResponse
    {
        $isSubmittingMfa = $this->isSubmittingMultiFactorChallenge();
        $throttleKey = $this->userIpThrottleKey();

        if (! $isSubmittingMfa && RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = max(1, RateLimiter::availableIn($throttleKey));
            $email = (string) ($this->data['email'] ?? '');
            $ip = (string) (request()->ip() ?? 'unknown');

            LoginRateLimitAuditor::record($email, $ip, $seconds);

            $this->getRateLimitedNotification(new TooManyRequestsException(
                static::class,
                'authenticate',
                $ip,
                $seconds,
            ))?->send();

            return null;
        }

        try {
            $response = parent::authenticate();
        } catch (ValidationException $exception) {
            if (! $isSubmittingMfa) {
                RateLimiter::hit($throttleKey, self::DECAY_SECONDS);
            }

            throw $exception;
        }

        if ($response !== null) {
            RateLimiter::clear($throttleKey);
        }

        return $response;
    }

    public static function throttleKey(string $email, string $ip): string
    {
        return 'sigcm:login:'.hash('sha256', mb_strtolower(trim($email)).'|'.$ip);
    }

    private function userIpThrottleKey(): string
    {
        return self::throttleKey(
            (string) ($this->data['email'] ?? ''),
            (string) (request()->ip() ?? 'unknown'),
        );
    }
}
