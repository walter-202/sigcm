<?php

declare(strict_types=1);

namespace Walter\Waitlist\Filament\Resources\WaitlistEntries\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Walter\Waitlist\Enums\WaitlistStatus;
use Walter\Waitlist\Filament\Resources\WaitlistEntries\WaitlistEntryResource;
use Walter\Waitlist\Services\WaitlistService;

class ListWaitlistEntries extends ListRecords
{
    protected static string $resource = WaitlistEntryResource::class;

    public function getTitle(): string
    {
        return (string) __('waitlist-filament::messages.plural');
    }

    /** @var array<string, int>|null */
    private ?array $statusCounts = null;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        $tabs = [
            'all' => Tab::make(__('waitlist-filament::messages.tabs.all'))
                ->badge(fn (): int => array_sum($this->counts())),
        ];

        foreach ([WaitlistStatus::Offered, WaitlistStatus::Waiting, WaitlistStatus::Booked, WaitlistStatus::Expired, WaitlistStatus::Cancelled] as $status) {
            $tabs[$status->value] = Tab::make(__('waitlist-filament::messages.tabs.'.$status->value))
                ->badge(fn (): int => $this->counts()[$status->value] ?? 0)
                ->modifyQueryUsing(static fn (Builder $query): Builder => $query->where('status', $status->value));
        }

        return $tabs;
    }

    /** @return array<string, int> Conteos de la sede, compartidos solo durante esta petición. */
    private function counts(): array
    {
        return $this->statusCounts ??= WaitlistEntryResource::getEloquentQuery()
            ->toBase()->selectRaw('status, count(*) as total')
            ->groupBy('status')->pluck('total', 'status')->all();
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
