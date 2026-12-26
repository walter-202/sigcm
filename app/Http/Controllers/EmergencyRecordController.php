<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Filament\Resources\Patients\PatientResource;
use App\Models\Patient;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\EmergencyAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

final class EmergencyRecordController extends Controller
{
    public function __invoke(Patient $patient): Response
    {
        $actor = Auth::user();
        $grant = EmergencyAccess::authorizeRead($actor, $patient);
        $expiresAt = Carbon::parse($grant->expires_at);
        $record = $patient->clinicalRecord()->first(['id', 'medical_history', 'surgical_history']);
        ClinicalAccess::record($actor, $patient->id, 'clinical_records', $record?->id, 'view', $grant->reason, $expiresAt);

        return response()->view('emergency-record', [
            'name' => $patient->full_name,
            'id' => $patient->id,
            'grantId' => $grant->id,
            'expiresAt' => $expiresAt->timezone('America/La_Paz'),
            'record' => $record,
            'allergies' => $patient->allergies()->where('clinical_status', 'active')
                ->get(['substance', 'reaction', 'verification_status']),
            'medications' => $patient->medications()->where('status', 'active')
                ->get(['medication_name', 'dose', 'frequency']),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function end(Request $request, Patient $patient): RedirectResponse
    {
        EmergencyAccess::end(Auth::user(), $patient, $request->integer('grant_id'));

        return redirect()->to(PatientResource::getUrl('view', ['record' => $patient->id], panel: 'admin'));
    }
}
