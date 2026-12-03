<?php

use App\Models\MedicalConsultation;
use App\Models\Payment;
use App\Models\Prescription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

Route::get('/', function (): RedirectResponse {
    return redirect('/admin');
});

Route::middleware('auth')->group(function (): void {
    Route::get('/consultas/{consultation}/imprimir', function (MedicalConsultation $consultation): View {
        abort_unless(Auth::user()?->can('view', $consultation) ?? false, 403);

        $consultation->loadMissing([
            'patient.clinicalRecord',
            'doctor',
            'observations',
            'diagnoses',
            'prescriptions.items',
            'clinicalOrders',
            'referrals',
            'amendments.author',
        ]);

        return view('print.consultation-summary', [
            'consultation' => $consultation,
        ]);
    })->name('sigcm.print.consultation');

    Route::get('/recetas/{prescription}/imprimir', function (Prescription $prescription): View {
        abort_unless(Auth::user()?->can('view', $prescription) ?? false, 403);

        $prescription->loadMissing([
            'consultation.patient.clinicalRecord',
            'consultation.doctor',
            'items',
        ]);

        return view('print.prescription', [
            'prescription' => $prescription,
        ]);
    })->name('sigcm.print.prescription');
});

Route::middleware('auth')->group(function (): void {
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
    })->name('sigcm.cobros.receipt');
});
