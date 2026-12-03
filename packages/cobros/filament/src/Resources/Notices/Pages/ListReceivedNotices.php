<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Resources\Notices\Pages;

use Filament\Resources\Pages\ListRecords;
use Walter\Cobros\Filament\Resources\Notices\ReceivedNoticeResource;

class ListReceivedNotices extends ListRecords
{
    protected static string $resource = ReceivedNoticeResource::class;

    public function getTitle(): string
    {
        return (string) __('cobros-filament::notices.title');
    }
}
