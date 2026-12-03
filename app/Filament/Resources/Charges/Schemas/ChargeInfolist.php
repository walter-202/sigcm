<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Schemas;

use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Walter\Cobros\Money;

/**
 * Detalle del cobro (P0-A): además del código y el importe, muestra quién paga
 * (paciente y CI), qué se cobra (servicio, concepto) y a qué atención
 * corresponde (cita con enlace al médico).
 */
class ChargeInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('caja.charges.section'))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        // La relación es morph (`payable`); no se puede usar
                        // `patient.full_name` como ruta de atributo, así que el
                        // estado se resuelve desde el registro.
                        TextEntry::make('patient_full_name')
                            ->label(__('caja.charges.fields.patient'))
                            ->state(fn (Charge $record): string => self::patientName($record))
                            ->color('primary')
                            ->url(fn (Charge $record): ?string => self::patient($record) instanceof Patient
                                ? PatientResource::getUrl('view', ['record' => $record->getAttribute('payable_id')])
                                : null),
                        TextEntry::make('patient_document')
                            ->label(__('caja.charges.fields.document'))
                            ->state(fn (Charge $record): string => self::patientDocumentNumber($record)),
                        TextEntry::make('appointment_id')
                            ->label(__('caja.charges.fields.appointment'))
                            ->formatStateUsing(fn (mixed $state, Charge $record): string => self::appointmentLabel($record))
                            ->color(fn (Charge $record): ?string => $record->appointment instanceof Appointment ? 'primary' : null)
                            ->url(fn (Charge $record): ?string => $record->appointment instanceof Appointment
                                ? AppointmentResource::getUrl('view', ['record' => $record->getAttribute('appointment_id')])
                                : null),
                        TextEntry::make('appointment_doctor')
                            ->label(__('caja.charges.fields.doctor'))
                            ->state(fn (Charge $record): string => self::doctorName($record)),
                        TextEntry::make('service_name')
                            ->label(__('caja.charges.fields.service'))
                            ->state(fn (Charge $record): string => self::serviceName($record)),
                        TextEntry::make('public_id')
                            ->label(__('caja.charges.fields.code'))
                            ->copyable(),
                        TextEntry::make('concept')->label(__('caja.charges.fields.concept')),
                        TextEntry::make('status')
                            ->label(__('caja.charges.fields.status'))
                            ->badge()
                            ->formatStateUsing(fn (mixed $state): string => $state instanceof \BackedEnum
                                ? __('caja.charge_states.'.$state->value)
                                : (string) $state),
                        TextEntry::make('amount')
                            ->label(__('caja.charges.fields.amount'))
                            ->state(fn (Charge $record): string => $record->amount->format()),
                        TextEntry::make('paid_amount')
                            ->label(__('caja.charges.fields.paid'))
                            ->state(fn (Charge $record): string => Money::formatCents(
                                (int) $record->getAttribute('paid_amount_cents') ?: 0,
                            )),
                        TextEntry::make('balance')
                            ->label(__('caja.charges.fields.balance'))
                            ->state(fn (Charge $record): string => $record->balance()->format())
                            ->badge()
                            ->color(fn (Charge $record): string => $record->isPaid() || $record->isVoided() ? 'gray' : 'warning'),
                        TextEntry::make('reference')->label(__('caja.charges.fields.reference')),
                    ]),
            ]);
    }

    private static function doctorOfAppointment(Appointment $appointment): string
    {
        $doctor = $appointment->doctor;

        return $doctor instanceof Doctor ? (string) $doctor->getAttribute('full_name') : '—';
    }

    private static function patientName(Charge $record): string
    {
        $patient = self::patient($record);

        return $patient instanceof Patient ? (string) $patient->getAttribute('full_name') : (string) __('caja.charges.fields.no_patient');
    }

    private static function patientDocumentNumber(Charge $record): string
    {
        $patient = self::patient($record);

        return $patient instanceof Patient ? (string) ($patient->getAttribute('document_number') ?? '—') : '—';
    }

    private static function doctorName(Charge $record): string
    {
        $appointment = $record->appointment;

        if (! $appointment instanceof Appointment) {
            return '—';
        }

        $doctor = $appointment->doctor;

        return $doctor instanceof Doctor ? (string) $doctor->getAttribute('full_name') : '—';
    }

    private static function serviceName(Charge $record): string
    {
        $service = $record->service;

        return $service instanceof Service ? (string) $service->name : '—';
    }

    private static function patient(Charge $record): ?Patient
    {
        $payable = $record->payable;

        return $payable instanceof Patient ? $payable : null;
    }

    private static function appointmentLabel(Charge $record): string
    {
        $appointment = $record->appointment;

        if (! $appointment instanceof Appointment) {
            return __('caja.charges.without_appointment');
        }

        return __('caja.charges.appointment_summary', [
            'id' => $appointment->getKey(),
            'date' => $appointment->getAttribute('starts_at')?->format('d/m/Y H:i') ?? '—',
            'doctor' => self::doctorOfAppointment($appointment),
        ]);
    }
}
