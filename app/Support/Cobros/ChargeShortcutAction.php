<?php

declare(strict_types=1);

namespace App\Support\Cobros;

use App\Filament\Resources\Charges\ChargeResource;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Patient;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Walter\Cobros\Enums\ChargeState;

/**
 * Acción «Cobrar» compartida por la ficha del paciente y la vista de la cita.
 *
 * Solo aparece si hay un cobro **abierto**; lleva a su detalle para registrar el
 * pago. Si hay más de uno, usa el más antiguo (el que lleva más tiempo en caja).
 */
final class ChargeShortcutAction
{
    /**
     * Para `ViewPatient`: el registro de la página es el paciente.
     */
    public static function forPatient(): Action
    {
        return Action::make('cobrar')
            ->label(__('caja.actions.charge'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->visible(fn (Patient $record): bool => self::openChargeForPatient($record) instanceof Charge)
            ->url(fn (Patient $record): ?string => ($charge = self::openChargeForPatient($record)) instanceof Charge
                ? ChargeResource::getUrl('view', ['record' => $charge->getKey()])
                : null);
    }

    /**
     * Para la tabla/ficha de citas: recibe la cita.
     */
    public static function forAppointment(): Action
    {
        return Action::make('cobrar')
            ->label(__('caja.actions.charge'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->visible(fn (Appointment $record): bool => self::openChargeForAppointment($record) instanceof Charge)
            ->url(fn (Appointment $record): ?string => ($charge = self::openChargeForAppointment($record)) instanceof Charge
                ? ChargeResource::getUrl('view', ['record' => $charge->getKey()])
                : null);
    }

    /**
     * Cobro abierto del paciente (el más antiguo).
     */
    public static function openChargeForPatient(Patient $patient): ?Charge
    {
        /** @var Charge|null $charge */
        $charge = Charge::query()
            ->where('payable_type', Patient::class)
            ->where('payable_id', $patient->getKey())
            ->where('status', ChargeState::Open->value)
            ->orderBy('id')
            ->first();

        return $charge;
    }

    /**
     * Cobro abierto de la cita.
     */
    public static function openChargeForAppointment(Appointment $appointment): ?Charge
    {
        if ($appointment->relationLoaded('charge')) {
            $loaded = $appointment->getRelation('charge');

            return $loaded instanceof Charge && $loaded->isOpen() && $loaded->site_id === $appointment->site_id
                ? $loaded : null;
        }

        /** @var Charge|null $charge */
        $charge = Charge::query()
            ->where('appointment_id', $appointment->getKey())
            ->where('status', ChargeState::Open->value)
            ->first();

        return $charge;
    }
}
