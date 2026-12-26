<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Models\AccessEvent;
use App\Models\Patient;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Dispatcher;
use Illuminate\Support\Str;

final class EmergencyAccess
{
    private const string SESSION_KEY = 'sigcm.emergency_grant';

    public static function minutes(): int
    {
        return max(1, min(1440, (int) config('sigcm.break_glass_minutes', 60)));
    }

    public static function allowed(?User $actor, Patient $patient): bool
    {
        // Gate::before de Shield no debe conceder el permiso excepcional.
        if (! $actor?->is_active || ! $patient->is_active || ! $actor->checkPermissionTo('break_glass')
            || ! $actor->hasRole('medico') || $actor->hasRole('recepcion') || ! $actor->can('view', $patient)) {
            return false;
        }

        $site = app(CurrentSite::class)->resolveId($actor);

        return $site !== null
            && $actor->sites()->whereKey($site)->where('sites.is_active', true)->exists()
            && $actor->doctor()->where('is_active', true)
                ->whereHas('sites', fn ($query) => $query->whereKey($site))->exists();
    }

    public static function grant(User $actor, Patient $patient, string $reason): void
    {
        abort_unless(self::allowed($actor, $patient), 403);
        $reason = Str::squish($reason);
        validator(compact('reason'), ['reason' => ['required', 'string', 'min:20', 'max:500']])->validate();

        $id = DB::transaction(function () use ($actor, $patient, $reason): int {
            $id = ClinicalAccess::record($actor, $patient->id, 'clinical_records', null,
                'grant', $reason, now()->addMinutes(self::minutes()));
            $admins = User::role('super_admin')->where('is_active', true)->get();
            abort_if($admins->isEmpty(), 503, __('accesos.no_recipient'));
            Dispatcher::sendNow($admins, Notification::make()->warning()
                ->title(__('accesos.emergency'))
                ->body(__('accesos.alert', ['event' => $id, 'actor' => $actor->id]))
                ->toDatabase());

            return $id;
        });
        session([self::SESSION_KEY => $id]);
    }

    public static function end(User $actor, Patient $patient, int $grantId): void
    {
        $grant = self::authorizeRead($actor, $patient);
        abort_unless($grant->id === $grantId, 403);
        session()->forget(self::SESSION_KEY);
    }

    public static function authorizeRead(User $actor, Patient $patient): AccessEvent
    {
        abort_unless(self::allowed($actor, $patient), 403);
        $grant = AccessEvent::query()->whereKey(session(self::SESSION_KEY))
            ->where('action', 'grant')->where('emergency', true)
            ->where('actor_user_id', $actor->id)->where('patient_id', $patient->id)
            ->where('site_id', app(CurrentSite::class)->resolveId($actor))
            ->where('expires_at', '>', now())->first();
        abort_unless($grant instanceof AccessEvent, 403, __('accesos.expired'));

        return $grant;
    }
}
