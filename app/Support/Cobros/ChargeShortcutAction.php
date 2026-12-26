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
 * Acción de cobro compartida por la ficha del paciente y la vista de la cita.
 *
 * Solo aparece si hay un cobro **abierto**; lleva a su detalle para consultar o registrar el
 * pago. Si hay más de uno, usa el más antiguo (el que lleva más tiempo en caja).
 */
final class ChargeShortcutAction
{
    /**
     * Para `ViewPatient`: el registro de la página es el paciente.
     */
    public static function forPatient(): Action
    {
        return self::shortcut()
            ->visible(fn (Patient $record): bool => self::canView(self::openChargeForPatient($record)))
            ->url(fn (Patient $record): ?string => self::detailUrl(self::openChargeForPatient($record)));
    }

    public static function forAppointment(): Action
    {
        return self::shortcut()
            ->visible(fn (Appointment $record): bool => self::canView(self::openChargeForAppointment($record)))
            ->url(fn (Appointment $record): ?string => self::detailUrl(self::openChargeForAppointment($record)));
    }

    private static function shortcut(): Action
    {
        $canCollect = static fn (): bool => auth()->user()?->can('Create:Payment') ?? false;

        return Action::make('cobrar')
            ->label(static fn (): string => __($canCollect() ? 'caja.actions.charge' : 'caja.actions.view_charge'))
            ->icon(static fn (): Heroicon => $canCollect() ? Heroicon::OutlinedBanknotes : Heroicon::OutlinedEye)
            ->color(static fn (): string => $canCollect() ? 'success' : 'gray');
    }

    private static function canView(?Charge $charge): bool
    {
        return $charge !== null && ChargeResource::canView($charge);
    }

    private static function detailUrl(?Charge $charge): ?string
    {
        return $charge !== null && self::canView($charge)
            ? ChargeResource::getUrl('view', ['record' => $charge->getKey()])
            : null;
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
