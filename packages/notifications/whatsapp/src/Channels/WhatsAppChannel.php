<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Channels;

use Illuminate\Notifications\Notification;
use Throwable;
use Walter\WhatsApp\Contracts\TenantResolver;
use Walter\WhatsApp\Data\WhatsAppMessage;
use Walter\WhatsApp\Events\WhatsAppMessageFailed;
use Walter\WhatsApp\Events\WhatsAppMessageSent;
use Walter\WhatsApp\Http\WhatsAppClient;
use Walter\WhatsApp\Support\WhatsAppCredentialRepository;

/**
 * Canal de notificaciones Laravel para WhatsApp Cloud API.
 *
 * Las notificaciones que usen este canal deben implementar `toWhatsApp(object $notifiable): ?WhatsAppMessage`.
 */
final class WhatsAppChannel
{
    public function __construct(
        private readonly WhatsAppClient $client,
        private readonly WhatsAppCredentialRepository $credentials,
        private readonly ?TenantResolver $tenantResolver = null,
    ) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! method_exists($notification, 'toWhatsApp')) {
            return;
        }

        try {
            $message = $notification->toWhatsApp($notifiable);
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        if (! $message instanceof WhatsAppMessage || trim($message->to) === '') {
            return;
        }

        $tenantId = $this->resolveTenantId($message, $notification);
        $credentials = $this->credentials->forTenant($tenantId);

        if (! $credentials->isComplete()) {
            return;
        }

        try {
            $result = $this->client->send($credentials, $message);
            WhatsAppMessageSent::dispatch($result, $tenantId);
        } catch (Throwable $exception) {
            report($exception);
            WhatsAppMessageFailed::dispatch($message->to, $tenantId, $exception->getMessage());
        }
    }

    private function resolveTenantId(WhatsAppMessage $message, Notification $notification): ?int
    {
        if ($message->tenantId !== null) {
            return $message->tenantId;
        }

        if (method_exists($notification, 'whatsAppTenantId')) {
            $resolved = $notification->whatsAppTenantId();

            if (is_int($resolved)) {
                return $resolved;
            }
        }

        return $this->tenantResolver?->currentId();
    }
}
