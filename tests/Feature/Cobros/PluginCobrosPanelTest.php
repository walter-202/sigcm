<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use Filament\Facades\Filament;
use Filament\Panel;
use Tests\TestCase;
use Walter\Cobros\Filament\Pages\CobrosCredentials;
use Walter\Cobros\Filament\Resources\Notices\ReceivedNoticeResource;

final class PluginCobrosPanelTest extends TestCase
{
    public function test_las_pantallas_solo_se_registran_en_el_panel_configurado(): void
    {
        $admin = Filament::getPanel('admin');
        $otro = Panel::make()->id('otro');

        $this->assertContains(CobrosCredentials::class, $admin->getPages());
        $this->assertContains(ReceivedNoticeResource::class, $admin->getResources());
        $this->assertFalse($otro->hasPlugin('filament-cobros'));
        $this->assertNotContains(CobrosCredentials::class, $otro->getPages());
        $this->assertNotContains(ReceivedNoticeResource::class, $otro->getResources());
    }
}
