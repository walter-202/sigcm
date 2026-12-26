<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Resources\SiatInvoices\Tables;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Models\SiatInvoice;
use Walter\Cobros\Siat\Services\SiatInvoiceService;

final class SiatInvoicesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('issued_at', 'desc')
            ->columns([
                TextColumn::make('invoice_number')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.invoice_number'))
                    ->sortable()
                    ->searchable(),
                TextColumn::make('cuf')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.cuf'))
                    ->limit(18)
                    ->copyable()
                    ->searchable(),
                TextColumn::make('sector_code')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.sector'))
                    ->formatStateUsing(static fn (mixed $state): string => $state instanceof SiatSector ? $state->label() : (string) $state)
                    ->badge(),
                TextColumn::make('buyer_name')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.buyer'))
                    ->searchable(),
                TextColumn::make('buyer_document')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.document'))
                    ->searchable(),
                TextColumn::make('amount_cents')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.amount'))
                    ->formatStateUsing(static fn (SiatInvoice $record): string => $record->money()->format()),
                TextColumn::make('status')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.status'))
                    ->formatStateUsing(static fn (SiatInvoice $record): string => $record->needsConfirmation()
                        ? __('cobros-siat-filament::messages.invoices.messages.unconfirmed') : $record->status->label())
                    ->color(static fn (SiatInvoice $record): string => $record->needsConfirmation() ? 'warning' : match ($record->status) {
                        SiatInvoiceStatus::Accepted => 'success',
                        SiatInvoiceStatus::Observed, SiatInvoiceStatus::Pending => 'warning',
                        SiatInvoiceStatus::Failed, SiatInvoiceStatus::Annulled => 'danger',
                        default => 'gray',
                    })
                    ->badge(),
                TextColumn::make('issued_at')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.issued_at'))
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.status'))
                    ->options(collect(SiatInvoiceStatus::cases())
                        ->mapWithKeys(static fn (SiatInvoiceStatus $status): array => [$status->value => $status->label()])
                        ->all()),
                SelectFilter::make('sector_code')
                    ->label(__('cobros-siat-filament::messages.invoices.columns.sector'))
                    ->options(collect(SiatSector::cases())
                        ->mapWithKeys(static fn (SiatSector $sector): array => [$sector->value => $sector->label()])
                        ->all()),
            ])
            ->recordActions([
                Action::make('consult')
                    ->label(__('cobros-siat-filament::messages.invoices.actions.consult'))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->visible(static fn (SiatInvoice $record): bool => ! $record->status->isFinal())
                    ->action(static function (SiatInvoice $record): void {
                        try {
                            $updated = app(SiatInvoiceService::class)->consult($record);

                            Notification::make()
                                ->title(__('cobros-siat-filament::messages.invoices.messages.consulted', [
                                    'status' => $updated->needsConfirmation()
                                        ? __('cobros-siat-filament::messages.invoices.messages.unconfirmed')
                                        : $updated->status->label(),
                                ]))
                                ->status($updated->isAccepted() ? 'success' : 'warning')
                                ->send();
                        } catch (SiatException $exception) {
                            Notification::make()
                                ->title(__('cobros-siat-filament::messages.invoices.messages.consult_failed'))
                                ->body($exception->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                Action::make('downloadXml')
                    ->label(__('cobros-siat-filament::messages.invoices.actions.download_xml'))
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->visible(static fn (SiatInvoice $record): bool => filled($record->xml_path))
                    ->action(static function (SiatInvoice $record): ?StreamedResponse {
                        $disk = (string) ($record->xml_disk ?: config('cobros-siat.storage.disk', 'local'));
                        $path = (string) $record->xml_path;

                        if ($path === '' || ! Storage::disk($disk)->exists($path)) {
                            Notification::make()
                                ->title(__('cobros-siat-filament::messages.invoices.messages.xml_missing'))
                                ->danger()
                                ->send();

                            return null;
                        }

                        return Storage::disk($disk)->download($path, "factura-siat-{$record->invoice_number}.xml");
                    }),
            ]);
    }
}
