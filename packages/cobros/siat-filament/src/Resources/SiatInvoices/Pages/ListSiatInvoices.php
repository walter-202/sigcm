<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Resources\SiatInvoices\Pages;

use Filament\Resources\Pages\ListRecords;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\SiatInvoiceResource;

class ListSiatInvoices extends ListRecords
{
    protected static string $resource = SiatInvoiceResource::class;
}
