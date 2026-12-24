<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Walter\WhatsApp\Channels\WhatsAppChannel;
use Walter\WhatsApp\Data\WhatsAppCredentials;
use Walter\WhatsApp\Data\WhatsAppMessage;
use Walter\WhatsApp\Events\WhatsAppMessageFailed;
use Walter\WhatsApp\Events\WhatsAppMessageSent;
use Walter\WhatsApp\Models\WhatsAppCredential;
use Walter\WhatsApp\Support\WhatsAppCredentialRepository;
use Walter\WhatsApp\Tests\TestCase;

final class WhatsAppChannelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    #[Test]
    public function envia_plantilla_con_credenciales_cifradas_de_la_sede_y_oculta_payload(): void
    {
        Event::fake([WhatsAppMessageSent::class]);

        $repo = $this->app->make(WhatsAppCredentialRepository::class);
        $model = $repo->save(1, new WhatsAppCredentials(
            token: 'EAAG-secreto-sede-1',
            phoneNumberId: '100200300',
            graphBaseUrl: 'https://graph.facebook.com',
            graphVersion: '21.0',
            defaultTemplateName: 'recordatorio_cita',
        ));

        self::assertInstanceOf(WhatsAppCredential::class, $model);
        self::assertArrayNotHasKey('payload', $model->toArray());

        Http::fake([
            'https://graph.facebook.com/v21.0/100200300/messages' => Http::response([
                'messages' => [['id' => 'wamid.HBgNNTkx']],
            ], 200),
        ]);

        $channel = $this->app->make(WhatsAppChannel::class);
        $notification = new class extends Notification
        {
            public function toWhatsApp(object $notifiable): WhatsAppMessage
            {
                return WhatsAppMessage::template(
                    to: '7012-3456',
                    templateName: 'recordatorio_cita',
                    parameters: ['Ana', '25/12/2026 09:00'],
                    tenantId: 1,
                );
            }
        };

        $channel->send(new \stdClass, $notification);

        Http::assertSent(static function (Request $request): bool {
            $body = $request->data();

            return $request->hasHeader('Authorization', 'Bearer EAAG-secreto-sede-1')
                && $body['to'] === '59170123456'
                && $body['type'] === 'template'
                && $body['template']['name'] === 'recordatorio_cita'
                && $body['template']['components'][0]['parameters'][0]['text'] === 'Ana';
        });

        Event::assertDispatched(WhatsAppMessageSent::class, static fn (WhatsAppMessageSent $event): bool => $event->tenantId === 1
            && $event->result->messageId === 'wamid.HBgNNTkx'
            && $event->result->usedTemplate === true);
    }

    #[Test]
    public function aisla_credenciales_por_sede_y_no_usa_env_por_defecto(): void
    {
        $repo = $this->app->make(WhatsAppCredentialRepository::class);
        $repo->save(1, new WhatsAppCredentials(
            token: 'token-sede-1',
            phoneNumberId: '111',
            graphBaseUrl: 'https://graph.facebook.com',
            graphVersion: '21.0',
        ));

        $channel = $this->app->make(WhatsAppChannel::class);
        $notification = new class extends Notification
        {
            public function toWhatsApp(object $notifiable): WhatsAppMessage
            {
                return WhatsAppMessage::text('70123456', 'Recordatorio', tenantId: 2);
            }
        };

        $channel->send(new \stdClass, $notification);

        Http::assertNothingSent();
    }

    #[Test]
    public function registra_evento_de_fallo_sin_romper_el_flujo_cuando_graph_falla(): void
    {
        Event::fake([WhatsAppMessageFailed::class]);

        $this->app->make(WhatsAppCredentialRepository::class)->save(1, new WhatsAppCredentials(
            token: 'token-sede-1',
            phoneNumberId: '111',
            graphBaseUrl: 'https://graph.facebook.com',
            graphVersion: '21.0',
        ));

        Http::fake([
            'https://graph.facebook.com/v21.0/111/messages' => Http::response(['error' => 'Unauthorized'], 401),
        ]);

        $channel = $this->app->make(WhatsAppChannel::class);
        $notification = new class extends Notification
        {
            public function toWhatsApp(object $notifiable): WhatsAppMessage
            {
                return WhatsAppMessage::text('70123456', 'Hola', tenantId: 1);
            }
        };

        $channel->send(new \stdClass, $notification);

        Event::assertDispatched(WhatsAppMessageFailed::class, static fn (WhatsAppMessageFailed $event): bool => $event->tenantId === 1
            && str_contains($event->reason, '401'));
    }

    #[Test]
    public function una_respuesta_exitosa_sin_id_no_confirma_el_envio(): void
    {
        Event::fake([WhatsAppMessageSent::class, WhatsAppMessageFailed::class]);
        $this->app->make(WhatsAppCredentialRepository::class)->save(1, new WhatsAppCredentials(
            token: 'demo', phoneNumberId: '111', graphBaseUrl: 'https://graph.facebook.com', graphVersion: '21.0',
        ));
        Http::fake(['*/111/messages' => Http::response(['messages' => []], 200)]);
        $notification = new class extends Notification
        {
            public function toWhatsApp(object $notifiable): WhatsAppMessage
            {
                return WhatsAppMessage::text('70123456', 'Prueba', tenantId: 1);
            }
        };

        $this->app->make(WhatsAppChannel::class)->send(new \stdClass, $notification);
        Http::assertSentCount(1);
        Event::assertNotDispatched(WhatsAppMessageSent::class);
        Event::assertDispatched(WhatsAppMessageFailed::class, 1);
    }
}
