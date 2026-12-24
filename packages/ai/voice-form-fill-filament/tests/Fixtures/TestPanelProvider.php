<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Filament\Tests\Fixtures;

use Filament\Panel;
use Filament\PanelProvider;

final class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->pages([DraftFormPage::class]);
    }
}
