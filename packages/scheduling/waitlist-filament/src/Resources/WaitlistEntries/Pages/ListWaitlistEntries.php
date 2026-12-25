<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Resources\WaitlistEntries\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use Walter\Waitlist\Services\WaitlistService;

class ListWaitlistEntries extends ListRecords
{
    protected static string $resource = WaitlistEntryResource::class;

    public function getTitle(): string
    {
        return (string) __('waitlist-filament::messages.plural');
    }

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('processDue')
                ->label(__('waitlist-filament::messages.actions.process_due'))
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(static function (): void {
                    $summary = app(WaitlistService::class)->processDue(WaitlistEntryResource::plugin()?->resolveCurrentSiteId());

                    Notification::make()
                        ->title(__('waitlist-filament::messages.messages.processed', [
                            'expired' => $summary['expired_past'],
                            'offered' => $summary['offered'],
                        ]))
                        ->success()
                        ->send();
                }),
        ];
    }
}
