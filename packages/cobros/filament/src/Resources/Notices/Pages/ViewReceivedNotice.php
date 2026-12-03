<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices\Pages;

use Filament\Resources\Pages\ViewRecord;
use Walter\Cobros\Filament\Resources\Notices\ReceivedNoticeResource;

class ViewReceivedNotice extends ViewRecord
{
    protected static string $resource = ReceivedNoticeResource::class;

    public function getTitle(): string
    {
        return (string) __('cobros-filament::notices.detail_title', [
            'id' => $this->getRecord()->getKey(),
        ]);
    }
}
