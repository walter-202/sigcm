<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Models\ClinicalOrder;
use App\Models\PatientConsent;
use App\Models\User;
use App\Policies\PatientConsentPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RevocarConsentimiento
{
    public function __construct(private readonly PatientConsentPolicy $policy) {}

    public function handle(User $actor, PatientConsent $consent, string $reason): PatientConsent
    {
        if (! $this->policy->viewAny($actor)) {
            throw new AuthorizationException;
        }

        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:1000']])->validate();

        return DB::transaction(function () use ($actor, $consent, $reason): PatientConsent {
            // La relación con la orden es inmutable. Leerla de BD antes de bloquear en orden estable.
            $orderId = PatientConsent::query()->whereKey($consent->id)->value('clinical_order_id');
            if ($orderId !== null) {
                ClinicalOrder::query()->lockForUpdate()->findOrFail($orderId);
            }

            $current = PatientConsent::query()->lockForUpdate()->findOrFail($consent->id);
            if (! $this->policy->record($actor, $current->patient, $current->consultation)) {
                throw new AuthorizationException;
            }
            if ($current->revoked_at !== null) {
                throw ValidationException::withMessages(['reason' => __('consents.errors.revoked')]);
            }

            $current->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'revocation_reason' => $reason,
            ])->save();

            return $current;
        });
    }
}
