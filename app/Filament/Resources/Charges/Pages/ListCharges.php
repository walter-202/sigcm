<?php

declare(strict_types=1);

namespace App\Filament\Resources\Charges\Pages;

use App\Actions\Cobros\CrearCobroManual;
use App\Filament\Resources\Charges\ChargeResource;
use App\Models\Patient;
use App\Models\Service;
use App\Support\Sites\CurrentSite;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;

/**
 * Lista de cobros con alta manual (P0-C) y pestaña «Por verificar».
 *
 * «Nuevo cobro» cubre la atención que no pasó por la agenda con servicio:
 * paciente + servicio, con el precio vigente de la sede activa congelado. Exige
 * una sede concreta (no «Todas»), porque el precio depende de la sede.
 *
 * Quien verifica transferencias no debería cazarlas por el filtro de estado del
 * cobro: el pago pendiente vive en otra tabla. La pestaña deja esas filas a un
 * clic, y el contador del menú avisa que hay trabajo.
 */
class ListCharges extends ListRecords
{
    protected static string $resource = ChargeResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->nuevoCobroAction(),
        ];
    }

    /**
     * Etiqueta del servicio con el precio de la sede activa (P2).
     */
    private static function serviceLabel(Service $service): string
    {
        $siteId = app(CurrentSite::class)->id();
        $price = $siteId === null ? null : $service->priceFor($siteId);

        return $price === null
            ? $service->name
            : $service->name.' · '.$price->formatted();
    }

    private function nuevoCobroAction(): Action
    {
        return Action::make('nuevoCobro')
            ->label(__('caja.actions.new_charge'))
            ->icon(Heroicon::OutlinedPlusCircle)
            ->color('primary')
            ->visible(fn (): bool => Auth::user()?->can('Create:Charge') ?? false)
            ->authorize(fn (): bool => Auth::user()?->can('Create:Charge') ?? false)
            ->modalHeading(__('caja.actions.new_charge'))
            // El aviso de sede va en un solo sitio (la descripción), y solo
            // cuando de verdad no hay sede concreta.
            ->modalDescription(fn (): string => app(CurrentSite::class)->id() === null
                ? __('caja.messages.charge_requires_site')
                : __('caja.messages.charge_description'))
            ->schema([
                Select::make('patient_id')
                    ->label(__('caja.fields.patient'))
                    ->options(fn (): array => Patient::query()
                        ->where('is_active', true)
                        ->orderBy('last_names')
                        ->orderBy('first_names')
                        ->get(['id', 'first_names', 'last_names', 'document_number'])
                        ->mapWithKeys(fn (Patient $patient): array => [
                            $patient->getKey() => trim($patient->full_name.' · '.($patient->document_number ?? '')),
                        ])
                        ->all())
                    ->searchable()
                    ->required(),
                Select::make('service_id')
                    ->label(__('caja.fields.service'))
                    ->options(fn (): array => Service::query()
                        ->where('is_active', true)
                        ->orderBy('name')
                        ->get()
                        ->mapWithKeys(fn (Service $service): array => [
                            $service->getKey() => self::serviceLabel($service),
                        ])
                        ->all())
                    ->searchable()
                    ->required()
                    ->helperText(fn (): ?string => app(CurrentSite::class)->id() === null
                        ? __('caja.messages.charge_requires_site')
                        : null),
            ])
            ->action(function (array $data): void {
                try {
                    $charge = app(CrearCobroManual::class)->execute(
                        patientId: (int) $data['patient_id'],
                        serviceId: (int) $data['service_id'],
                    );

                    Notification::make()
                        ->title(__('caja.messages.charge_created', ['amount' => $charge->amount->format()]))
                        ->success()
                        ->actions([
                            Action::make('abrirCobro')
                                ->label(__('caja.actions.view_detail'))
                                ->url(ChargeResource::getUrl('view', ['record' => $charge->getKey()])),
                        ])
                        ->send();

                    $this->redirect(ChargeResource::getUrl('view', ['record' => $charge->getKey()]));
                } catch (InvalidArgumentException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->danger()
                        ->send();

                    $this->halt();
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title(__('caja.messages.charge_sync_error'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();

                    $this->halt();
                }
            });
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $tabs = [
            'todos' => Tab::make(__('caja.charges.tabs.all')),
        ];

        if (auth()->user()?->can('Verify:Payment') ?? false) {
            $tabs['por_verificar'] = Tab::make(__('caja.charges.tabs.pending'))
                ->icon('heroicon-o-banknotes')
                ->badge(fn (): ?string => $this->pendingBadge())
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereHas(
                    'payments',
                    fn (Builder $payments): Builder => $payments->where('status', 'pending_verification'),
                ));
        }

        return $tabs;
    }

    /**
     * Número de cobros del alcance del usuario con un pago por verificar.
     */
    private function pendingBadge(): ?string
    {
        $count = ChargeResource::pendingVerificationQuery()->count();

        return $count > 0 ? (string) $count : null;
    }
}
