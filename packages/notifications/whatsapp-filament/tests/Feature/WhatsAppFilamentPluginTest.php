<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Filament\Tests\Feature;

use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Walter\WhatsApp\Filament\Pages\WhatsAppSettingsPage;
use Walter\WhatsApp\Filament\Tests\TestCase;
use Walter\WhatsApp\Support\WhatsAppCredentialRepository;

final class WhatsAppFilamentPluginTest extends TestCase
{
    #[Test]
    public function guarda_credenciales_sin_reexponer_token_y_envia_mensaje_de_prueba(): void
    {
        $this->actingAsAdmin();
        Http::preventStrayRequests();

        self::assertTrue(Filament::getCurrentPanel()?->hasPlugin('filament-whatsapp') ?? false);

        Livewire::test(WhatsAppSettingsPage::class)
            ->fillForm([
                'site_id' => 1,
                'phone_number_id' => '99887766',
                'graph_base_url' => 'https://graph.facebook.com',
                'graph_version' => '21.0',
                'default_template_name' => 'recordatorio_cita',
                'default_template_language' => 'es',
                'token' => 'EAAG-secreto-meta',
            ])
            ->call('save')
            ->assertNotified()
            ->assertSet('hasStoredToken', true)
            ->assertSet('data.token', null);

        $stored = $this->app->make(WhatsAppCredentialRepository::class)->forTenant(1);
        self::assertSame('EAAG-secreto-meta', $stored->token);
        self::assertSame('99887766', $stored->phoneNumberId);

        Http::fake([
            'https://graph.facebook.com/v21.0/99887766/messages' => Http::response([
                'messages' => [['id' => 'wamid.test']],
            ], 200),
        ]);

        Livewire::test(WhatsAppSettingsPage::class)
            ->callAction('sendTest', [
                'to' => '7012-3456',
                'body' => 'Hola desde prueba Filament',
            ])
            ->assertNotified();

        Http::assertSentCount(1);
    }
}
