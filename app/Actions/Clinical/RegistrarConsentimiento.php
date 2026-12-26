<?php

declare(strict_types=1);

namespace App\Actions\Clinical;

use App\Models\ClinicalDocument;
use App\Models\ClinicalOrder;
use App\Models\ConsentTemplate;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\User;
use App\Policies\PatientConsentPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RegistrarConsentimiento
{
    public function __construct(private readonly PatientConsentPolicy $policy) {}

    /** @param array<string, mixed> $data */
    public function handle(User $actor, Patient $patient, array $data, ?MedicalConsultation $consultation = null): PatientConsent
    {
        if (! $this->policy->record($actor, $patient, $consultation)) {
            throw new AuthorizationException;
        }

        $values = Validator::make($data, [
            'consent_template_id' => ['required', 'integer', 'min:1'],
            'clinical_order_id' => ['nullable', 'integer', 'min:1'],
            'clinical_document_id' => ['nullable', 'integer', 'min:1'],
            'signer' => ['required', 'in:paciente,representante'],
            'representative_name' => ['exclude_unless:signer,representante', 'required', 'string', 'max:160'],
            'representative_document' => ['exclude_unless:signer,representante', 'required', 'string', 'max:80'],
            'relationship' => ['exclude_unless:signer,representante', 'required', 'string', 'max:80'],
            'signed_at' => ['required', 'date', 'before_or_equal:now'],
            'paper_signed' => ['accepted'],
        ], ['paper_signed.accepted' => __('consents.errors.paper')])->validate();

        return DB::transaction(function () use ($actor, $patient, $consultation, $values): PatientConsent {
            // La misma fila de orden serializa altas, revocaciones e informes.
            $order = null;
            if (filled($values['clinical_order_id'] ?? null)) {
                $order = ClinicalOrder::query()->lockForUpdate()->find((int) $values['clinical_order_id']);
                if ($order === null || $order->status !== 'ordered' || $order->consultation_id !== $consultation?->id
                    || ! $actor->can('view', $order)) {
                    throw ValidationException::withMessages(['clinical_order_id' => __('consents.errors.order')]);
                }
            }

            $patient = Patient::query()->sharedLock()->findOrFail($patient->id);
            $consultation = $consultation === null ? null : MedicalConsultation::query()->sharedLock()->findOrFail($consultation->id);
            if (! $this->policy->record($actor, $patient, $consultation)) {
                throw new AuthorizationException;
            }

            $date = CarbonImmutable::parse($values['signed_at'])->setTimezone(config('app.timezone'));
            if ($order !== null && $order->ordered_at?->copy()->startOfMinute()->gt($date)) {
                throw ValidationException::withMessages(['signed_at' => __('consents.errors.before_order')]);
            }
            if ($patient->birth_date?->gt($date)) {
                throw ValidationException::withMessages(['signed_at' => __('consents.errors.date')]);
            }
            if ($values['signer'] === 'paciente'
                && ($patient->birth_date === null || $patient->birth_date->copy()->addYearsNoOverflow(18)->gt($date))) {
                throw ValidationException::withMessages(['signer' => __('consents.errors.representative')]);
            }

            $template = ConsentTemplate::query()->where('is_active', true)->sharedLock()->find((int) $values['consent_template_id']);
            if ($template === null) {
                throw ValidationException::withMessages(['consent_template_id' => __('consents.errors.template')]);
            }

            $document = null;
            if (filled($values['clinical_document_id'] ?? null)) {
                $document = ClinicalDocument::query()->where('patient_id', $patient->id)
                    ->where('document_type', 'consentimiento_informado')
                    ->sharedLock()->find((int) $values['clinical_document_id']);
                if ($document === null || ($document->consultation_id !== null && $document->consultation_id !== $consultation?->id)
                    || ! $actor->can('view', $document)
                    || ! Storage::disk('local')->exists($document->storage_path)) {
                    throw ValidationException::withMessages(['clinical_document_id' => __('consents.errors.document')]);
                }
            }

            return PatientConsent::query()->create([
                ...$values,
                'patient_id' => $patient->id,
                'consultation_id' => $consultation?->id,
                'clinical_order_id' => $order?->id,
                'clinical_document_id' => $document?->id,
                'template_version' => $template->version,
                'consent_type' => $template->consent_type,
                'signed_at' => $date,
                'paper_signed' => true,
                'recorded_by' => $actor->id,
            ])->refresh();
        });
    }
}
