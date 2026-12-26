<?php

use App\Http\Controllers\EmergencyRecordController;
use App\Http\Controllers\PrintConsentController;
use App\Http\Middleware\EnsureRoleMultiFactorAuthenticationIsEnabled;
use App\Http\Middleware\EnsureUserIsActive;
use App\Models\MedicalConsultation;
use App\Models\Payment;
use App\Models\Prescription;
use App\Models\Site;
use App\Models\User;
use App\Support\Audit\ClinicalAccess;
use App\Support\Audit\ClinicalCrossSiteAccess;
use App\Support\Cobros\ReceiptNumber;
use App\Support\Formatting\PrintableFormat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Money;

Route::get('/', function (): RedirectResponse {
    return redirect('/admin');
});

Route::middleware([
    'auth',
    EnsureUserIsActive::class,
    EnsureRoleMultiFactorAuthenticationIsEnabled::class,
])->group(function (): void {
    Route::get('/pacientes/{patient}/emergencia', EmergencyRecordController::class)->whereNumber('patient')->name('sigcm.emergency.patient');
    Route::post('/pacientes/{patient}/emergencia/finalizar', [EmergencyRecordController::class, 'end'])->whereNumber('patient')->name('sigcm.emergency.end');
    Route::get('/pacientes/{patient}/consentimientos/{template}/imprimir', PrintConsentController::class)
        ->whereNumber(['patient', 'template'])->name('sigcm.print.consent');

    Route::get('/consultas/{consultation}/imprimir', function (MedicalConsultation $consultation): View {
        $actor = Auth::user();
        abort_unless($actor?->can('view', $consultation) ?? false, 403);

        $consultation->loadMissing([
            'patient.clinicalRecord',
            'doctor.user',
            'registeredBy',
            'appointment',
            'observations',
            'diagnoses',
            'prescriptions.items',
            'clinicalOrders',
            'referrals',
            'amendments.author',
        ]);

        if ($actor instanceof User) {
            ClinicalAccess::record($actor, $consultation->patient_id, 'medical_consultations', $consultation->id, 'print');
            ClinicalCrossSiteAccess::recordIfCrossSite($actor, $consultation);
        }

        return view('print.consultation-summary', [
            'consultation' => $consultation,
        ]);
    })->name('sigcm.print.consultation');

    Route::get('/recetas/{prescription}/imprimir', function (Prescription $prescription): View {
        $actor = Auth::user();
        abort_unless($actor?->can('view', $prescription) ?? false, 403);

        $prescription->loadMissing([
            'consultation.patient.clinicalRecord',
            'consultation.doctor',
            'consultation.appointment',
            'items',
        ]);

        if ($actor instanceof User && $prescription->consultation instanceof MedicalConsultation) {
            ClinicalAccess::record($actor, $prescription->consultation->patient_id, 'prescriptions', (int) $prescription->getKey(), 'print');
            ClinicalCrossSiteAccess::recordIfCrossSite($actor, $prescription->consultation);
        }

        return view('print.prescription', [
            'prescription' => $prescription,
        ]);
    })->name('sigcm.print.prescription');
});

Route::middleware([
    'auth',
    EnsureUserIsActive::class,
    EnsureRoleMultiFactorAuthenticationIsEnabled::class,
])->group(function (): void {
    /**
     * Comprobante de un pago (#39). Va por una ruta autenticada y con permiso
     * porque el comprobante vive en el disco privado y contiene datos del
     * paciente; nunca se expone la ruta directa.
     */
    Route::get('/cobros/pagos/{payment}/comprobante', function (Payment $payment): StreamedResponse {
        abort_unless(Auth::user()?->can('view', $payment) ?? false, 403);
        abort_if(blank($payment->receipt_path), 404);

        $disk = Storage::disk((string) ($payment->receipt_disk ?? 'local'));

        abort_unless($disk->exists((string) $payment->receipt_path), 404);

        return $disk->response((string) $payment->receipt_path, null, [
            'Content-Disposition' => 'inline; filename="comprobante-'.$payment->getKey().'.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    })->whereNumber('payment')->name('sigcm.cobros.receipt');

    /**
     * Recibo imprimible de un pago (P0-B).
     *
     * Misma autorización que el comprobante: `View:Payment` + sede del usuario
     * (el `PaymentPolicy::view` ya compara la sede; una sede ajena responde 404
     * por la ruta, un médico sin el permiso recibe 403). Un pago rechazado no se
     * imprime; uno pendiente de verificación sí, con su aviso.
     */
    Route::get('/cobros/pagos/{payment}/recibo', function (Payment $payment): View {
        // `View:Payment` lo tiene también el médico (consulta cobros de sus
        // citas), pero el recibo es un documento de caja: exige además poder
        // cobrar (`Create:Payment`). Se comprueba el permiso, no el rol, para
        // que otros roles con esa capacidad (p. ej. administración de sede)
        // sigan funcionando.
        abort_unless(
            (Auth::user()?->can('view', $payment) ?? false)
            && (Auth::user()?->can('Create:Payment') ?? false),
            403,
        );

        // Solo los pagos confirmados tienen recibo; una transferencia pendiente
        // se muestra con su aviso (sin número) y un QR en proceso o un pago
        // rechazado no tienen recibo.
        abort_if(in_array($payment->status, [PaymentStatus::Rejected, PaymentStatus::Processing], true), 404);

        $charge = $payment->charge;
        /** @var Site|null $site */
        $site = $charge === null ? null : Site::query()->find($charge->getAttribute('site_id'));
        $patient = $charge?->payable;
        $appointment = $charge?->appointment;

        $document = null;

        if ($patient !== null) {
            $document = trim((string) $patient->getAttribute('document_number'));
            $document = $document === '' ? null : $document;
        }

        $confirmed = $payment->status === PaymentStatus::Completed;

        // El número y el saldo posterior solo existen para un pago confirmado.
        $number = $confirmed ? ReceiptNumber::for($payment) : null;
        $balanceAfter = $confirmed
            ? ($payment->getAttribute('balance_after_cents') !== null
                ? Money::formatCents((int) $payment->getAttribute('balance_after_cents'))
                : $charge?->balance()->format() ?? '—')
            : null;

        return view('print.receipt', [
            'payment' => $payment,
            'charge' => $charge,
            'site' => $site,
            'patient' => $patient,
            'document' => $document,
            'concept' => (string) ($charge?->getAttribute('concept') ?? '—'),
            'appointment' => $appointment === null
                ? __('caja.charges.without_appointment')
                : __('caja.charges.appointment_summary', [
                    'id' => $appointment->getKey(),
                    'date' => PrintableFormat::dateTime($appointment->getAttribute('starts_at')),
                    'doctor' => $appointment->doctor?->full_name ?? '—',
                ]),
            'method' => __("caja.methods.{$payment->method->value}"),
            'amount' => $payment->amount->format(),
            'balance' => $balanceAfter,
            'status' => $payment->status,
            'confirmed' => $confirmed,
            'reference' => $payment->getAttribute('reference'),
            'cashier' => $payment->getAttribute('registered_by') === null
                ? null
                : (User::query()->find((int) $payment->getAttribute('registered_by'))?->name),
            'number' => $number,
            'issuedAt' => PrintableFormat::dateTime($payment->getAttribute('completed_at') ?? $payment->getAttribute('created_at')),
        ]);
    })->whereNumber('payment')->name('sigcm.cobros.payment_receipt');
});
