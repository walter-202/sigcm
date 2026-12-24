<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Tables;

use App\Filament\Pages\AgendaMedicaPage;
use App\Filament\Pages\RecepcionHoy;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Money;

/**
 * Lista de cobros orientada a la caja (P0-A).
 *
 * La cajera busca por el paciente que tiene enfrente, no por el ULID: la fila
 * muestra paciente + CI, la cita (fecha y médico) y el saldo. El código queda
 * como columna oculta por defecto (se puede activar desde el selector de
 * columnas) y el concepto limita su ancho.
 */
class ChargesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'payable',
                'appointment.doctor',
                'service',
            ]))
            ->columns([
                TextColumn::make('public_id')
                    ->label(__('caja.charges.fields.code'))
                    ->copyable()
                    ->limit(14)
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('patient_name')
                    ->label(__('caja.charges.fields.patient'))
                    ->state(fn (Charge $record): string => self::patientName($record))
                    ->description(fn (Charge $record): ?string => self::patientDocument($record))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        // Todas las palabras deben aparecer en nombre, apellido o
                        // CI. `unaccent` + `ilike` hace la búsqueda insensible a
                        // mayúsculas y acentos («Maria Jose» encuentra «María
                        // José»), y los comodines del usuario se escapan para que
                        // `%` y `_` busquen literalmente (F8).
                        $words = preg_split('/\s+/u', trim($search)) ?: [];
                        $words = array_values(array_filter($words, static fn (string $word): bool => $word !== ''));

                        if ($words === []) {
                            return $query;
                        }

                        // El cobro apunta al paciente por morph (`payable`); se
                        // busca en sus columnas reales, no en un accessor.
                        return $query->where(function (Builder $sub) use ($words): void {
                            $sub->where('payable_type', Patient::class)
                                ->whereIn(
                                    'payable_id',
                                    Patient::query()
                                        ->select('id')
                                        ->where(function (Builder $patientQuery) use ($words): void {
                                            foreach ($words as $word) {
                                                $pattern = self::likePattern($word);

                                                $patientQuery->where(function (Builder $wordQuery) use ($pattern): void {
                                                    $wordQuery
                                                        ->whereRaw("unaccent(first_names) ilike ? escape '!'", [$pattern])
                                                        ->orWhereRaw("unaccent(last_names) ilike ? escape '!'", [$pattern])
                                                        ->orWhereRaw("unaccent(document_number) ilike ? escape '!'", [$pattern]);
                                                });
                                            }
                                        }),
                                );
                        });
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        // Orden por apellido del paciente; los cobros sin
                        // paciente quedan al final.
                        return $query->orderBy(
                            Patient::query()
                                ->select('last_names')
                                ->whereColumn('patients.id', 'cobros_charges.payable_id')
                                ->limit(1),
                            $direction,
                        );
                    }),
                TextColumn::make('appointment_id')
                    ->label(__('caja.charges.fields.appointment'))
                    ->state(fn (Charge $record): string => self::appointmentSummary($record))
                    ->description(fn (Charge $record): ?string => self::serviceName($record))
                    ->placeholder(__('caja.charges.without_appointment')),
                TextColumn::make('service.name')
                    ->label(__('caja.charges.fields.service'))
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('concept')
                    ->label(__('caja.charges.fields.concept'))
                    ->searchable()
                    ->limit(30)
                    ->toggleable(),
                TextColumn::make('amount')
                    ->label(__('caja.charges.fields.amount'))
                    ->state(fn (Charge $record): string => $record->amount->format())
                    ->sortable(query: fn ($query, string $direction) => $query->orderBy('amount_cents', $direction)),
                TextColumn::make('paid_amount')
                    ->label(__('caja.charges.fields.paid'))
                    ->state(fn (Charge $record): string => Money::formatCents(
                        (int) $record->getAttribute('paid_amount_cents') ?: 0,
                    ))
                    ->badge()
                    ->color(fn (Charge $record): string => $record->isPaid() ? 'success' : 'gray')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('balance')
                    ->label(__('caja.charges.fields.balance'))
                    ->state(fn (Charge $record): string => $record->balance()->format())
                    ->badge()
                    ->color(fn (Charge $record): string => $record->isPaid() || $record->isVoided() ? 'gray' : 'warning'),
                TextColumn::make('status')
                    ->label(__('caja.charges.fields.status'))
                    ->badge()
                    ->formatStateUsing(fn (ChargeState $state): string => __('caja.charge_states.'.$state->value))
                    ->color(fn (ChargeState $state): string => match ($state) {
                        ChargeState::Paid => 'success',
                        ChargeState::Voided => 'danger',
                        ChargeState::RequiresReview => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')
                    ->label(__('caja.charges.fields.created_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->label(__('caja.charges.fields.status'))
                    ->options(fn (): array => collect(ChargeState::cases())
                        ->mapWithKeys(fn (ChargeState $state): array => [$state->value => __('caja.charge_states.'.$state->value)])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ])
            ->emptyStateHeading(__('caja.charges.empty_heading'))
            ->emptyStateDescription(fn (): string => (Auth::user()?->can('Create:Charge') ?? false)
                ? (string) __('caja.charges.empty_description')
                : (string) __('caja.charges.empty_description_readonly'))
            ->emptyStateActions([
                Action::make('irRecepcionHoy')
                    ->label(__('caja.charges.go_reception_today'))
                    ->icon(Heroicon::OutlinedQueueList)
                    ->visible(fn (): bool => RecepcionHoy::canAccess())
                    ->url(fn (): string => RecepcionHoy::getUrl()),
                Action::make('irAgendaMedica')
                    ->label(__('caja.charges.go_agenda'))
                    ->icon(Heroicon::OutlinedCalendarDateRange)
                    ->color('gray')
                    ->visible(fn (): bool => Auth::user()?->can('viewAny', Appointment::class) ?? false)
                    ->url(fn (): string => AgendaMedicaPage::getUrl()),
            ]);
    }

    /**
     * Patrón `%palabra%` con `%`, `_` y `\` escapados (escape `!`).
     */
    private static function likePattern(string $word): string
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word);

        return '%'.$escaped.'%';
    }

    private static function patientName(Charge $record): string
    {
        $patient = self::patient($record);

        return $patient instanceof Patient ? (string) $patient->getAttribute('full_name') : (string) __('caja.charges.fields.no_patient');
    }

    private static function serviceName(Charge $record): ?string
    {
        $service = $record->service;

        return $service instanceof Service ? (string) $service->name : null;
    }

    private static function patient(Charge $record): ?Patient
    {
        $payable = $record->payable;

        return $payable instanceof Patient ? $payable : null;
    }

    private static function patientDocument(Charge $record): ?string
    {
        $patient = self::patient($record);

        if (! $patient instanceof Patient) {
            return null;
        }

        $document = trim((string) $patient->document_number);

        return $document === '' ? null : __('caja.charges.fields.document').': '.$document;
    }

    /**
     * Nombre del médico de la cita; la relación es genérica para Larastan.
     */
    private static function doctorOfAppointment(Appointment $appointment): string
    {
        $doctor = $appointment->doctor;

        return $doctor instanceof Doctor ? (string) $doctor->getAttribute('full_name') : '—';
    }

    /**
     * «Cita #12 · 22/12/2026 09:00 · Dra. …» o «Sin cita».
     */
    private static function appointmentSummary(Charge $record): string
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
