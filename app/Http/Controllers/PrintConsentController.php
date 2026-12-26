<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ConsentTemplate;
use App\Models\Patient;
use App\Models\User;
use App\Policies\PatientConsentPolicy;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\ClinicalCrossSiteAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PrintConsentController
{
    public function __invoke(Request $request, Patient $patient, ConsentTemplate $template, PatientConsentPolicy $policy): Response
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && $policy->viewAny($actor), 403);
        $data = $request->validate(['visit' => ['sometimes', 'integer', 'min:1'], 'order' => ['sometimes', 'integer', 'min:1']]);
        $visit = isset($data['visit']) ? $patient->medicalConsultations()->findOrFail((int) $data['visit']) : null;
        abort_unless($policy->record($actor, $patient, $visit), 403);
        abort_unless($template->is_active && (! isset($data['order']) || $visit), 404);
        $order = isset($data['order']) ? $visit?->clinicalOrders()->where('status', 'ordered')->findOrFail((int) $data['order']) : null;

        ClinicalAccess::record($actor, $patient->id, 'consent_templates', $template->id, 'print');
        ClinicalCrossSiteAccess::recordRelationReadIfCrossSite($actor, $patient, 'consent_templates', $template->id);

        return response()->view('print.consent', compact('patient', 'template', 'visit', 'order'))
            ->header('Cache-Control', 'private, no-store');
    }
}
