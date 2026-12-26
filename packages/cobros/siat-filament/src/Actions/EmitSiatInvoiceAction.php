<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Actions;

use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Siat\Data\SiatBuyer;
use Walter\Cobros\Siat\Data\SiatEmitRequest;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Filament\SiatFilamentPlugin;
use Walter\Cobros\Siat\Services\SiatInvoiceService;

/**
 * Acción reutilizable de Filament 5 para emitir una factura SIAT desde un `Charge` pagado.
 */
final class EmitSiatInvoiceAction
{
    /**
     * @param  (Closure(Charge): SiatBuyer)|null  $buyerResolver
     * @param  (Closure(Charge): list<SiatInvoiceItem>)|null  $hospitalItemsResolver
     */
    public static function make(
        ?Closure $buyerResolver = null,
        ?SiatSector $defaultSector = null,
        ?Closure $hospitalItemsResolver = null,
    ): Action {
        $sectors = [SiatSector::CompraVenta->value => SiatSector::CompraVenta->label()];
        if ($hospitalItemsResolver !== null) {
            $sectors[SiatSector::HospitalesClinicas->value] = SiatSector::HospitalesClinicas->label();
        }

        return Action::make('emitSiatInvoice')
            ->label(__('cobros-siat-filament::messages.invoices.actions.emit'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('primary')
            ->visible(static fn (Charge $record): bool => self::canEmit($record)
                && ($defaultSector !== SiatSector::HospitalesClinicas || $hospitalItemsResolver !== null))
            ->fillForm(static function (Charge $record) use ($buyerResolver, $defaultSector): array {
                $buyer = $buyerResolver !== null ? $buyerResolver($record) : null;

                return [
                    'buyer_name' => $buyer instanceof SiatBuyer ? $buyer->name : '',
                    'buyer_document' => $buyer instanceof SiatBuyer ? $buyer->documentNumber : '',
                    'buyer_complement' => $buyer instanceof SiatBuyer ? $buyer->complement : null,
                    'buyer_doc_type' => $buyer instanceof SiatBuyer ? $buyer->documentTypeCode : SiatBuyer::DOC_TYPE_CI,
                    'sector' => ($defaultSector ?? SiatSector::CompraVenta)->value,
                ];
            })
            ->schema([
                TextInput::make('buyer_name')
                    ->label(__('cobros-siat-filament::messages.emit_form.buyer_name'))
                    ->required()
                    ->maxLength(160),
                TextInput::make('buyer_document')
                    ->label(__('cobros-siat-filament::messages.emit_form.buyer_document'))
                    ->required()
                    ->maxLength(32),
                TextInput::make('buyer_complement')
                    ->label(__('cobros-siat-filament::messages.emit_form.buyer_complement'))
                    ->maxLength(12),
                Select::make('buyer_doc_type')
                    ->label(__('cobros-siat-filament::messages.emit_form.buyer_doc_type'))
                    ->options([
                        SiatBuyer::DOC_TYPE_CI => 'CI',
                        SiatBuyer::DOC_TYPE_NIT => 'NIT',
                        SiatBuyer::DOC_TYPE_PASAPORTE => 'Pasaporte',
                        SiatBuyer::DOC_TYPE_CEX => 'CEX',
                    ])
                    ->default(SiatBuyer::DOC_TYPE_CI)
                    ->required(),
                Select::make('sector')
                    ->label(__('cobros-siat-filament::messages.emit_form.sector'))
                    ->options($sectors)
                    ->required(),
            ])
            ->action(static function (Charge $record, array $data) use ($hospitalItemsResolver): void {
                abort_unless(self::canEmit($record), 403);
                $sector = SiatSector::tryFrom((int) ($data['sector'] ?? 0));
                abort_if($sector === null || ($sector === SiatSector::HospitalesClinicas && $hospitalItemsResolver === null), 422);
                $user = Auth::user();
                $userId = Auth::id();
                $issuedBy = is_object($user) && isset($user->name) ? (string) $user->name : 'caja';

                try {
                    $items = [];
                    if ($sector === SiatSector::HospitalesClinicas) {
                        $items = self::hospitalItems($hospitalItemsResolver($record));
                    }

                    $invoice = app(SiatInvoiceService::class)->emit(new SiatEmitRequest(
                        charge: $record,
                        buyer: new SiatBuyer(
                            name: (string) $data['buyer_name'],
                            documentNumber: (string) $data['buyer_document'],
                            documentTypeCode: (int) ($data['buyer_doc_type'] ?? SiatBuyer::DOC_TYPE_CI),
                            complement: filled($data['buyer_complement'] ?? null) ? (string) $data['buyer_complement'] : null,
                        ),
                        issuedBy: $issuedBy,
                        emittedByUserId: is_numeric($userId) ? (int) $userId : null,
                        sector: $sector,
                        items: $items,
                    ));

                    if (! $invoice->isAccepted()) {
                        Notification::make()
                            ->title(__('cobros-siat-filament::messages.invoices.messages.review', [
                                'number' => $invoice->invoice_number,
                                'status' => $invoice->needsConfirmation()
                                    ? __('cobros-siat-filament::messages.invoices.messages.unconfirmed')
                                    : $invoice->status->label(),
                            ]))
                            ->body(__('cobros-siat-filament::messages.invoices.messages.verify'))
                            ->warning()->persistent()->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('cobros-siat-filament::messages.invoices.messages.emitted', [
                            'number' => $invoice->invoice_number,
                            'status' => $invoice->status->label(),
                        ]))
                        ->success()
                        ->send();
                } catch (SiatException $exception) {
                    if ($exception->context()['confirmation_required'] ?? false) {
                        Notification::make()
                            ->title(__('cobros-siat-filament::messages.invoices.messages.unconfirmed'))
                            ->body(__('cobros-siat-filament::messages.invoices.messages.verify'))
                            ->warning()->persistent()->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('cobros-siat-filament::messages.invoices.messages.emit_failed'))
                        ->body($exception->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    /** @return non-empty-list<SiatInvoiceItem> */
    private static function hospitalItems(mixed $items): array
    {
        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            throw new SiatException((string) __('cobros-siat::messages.errors.sector17_details'));
        }

        foreach ($items as $item) {
            if (! $item instanceof SiatInvoiceItem) {
                throw new SiatException((string) __('cobros-siat::messages.errors.sector17_details'));
            }
        }

        return $items;
    }

    private static function canEmit(Charge $record): bool
    {
        $panel = Filament::getCurrentPanel();
        $plugin = $panel?->hasPlugin('filament-cobros-siat') ? $panel->getPlugin('filament-cobros-siat') : null;
        if ($plugin instanceof SiatFilamentPlugin) {
            $site = $plugin->resolveCurrentSiteId();
            if ($plugin->isReadOnlyBySite() || ($site !== null && (int) $record->getAttribute(Charge::cobrosTenantColumn()) !== $site)) {
                return false;
            }
        }

        return $record->isPaid();
    }
}
