<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Support;

use Walter\WhatsApp\Data\WhatsAppCredentials;
use Walter\WhatsApp\Models\WhatsAppCredential;

/**
 * Resuelve y guarda credenciales WhatsApp Cloud API aisladas por sede/tenant.
 */
final class WhatsAppCredentialRepository
{
    public function forTenant(?int $tenantId): WhatsAppCredentials
    {
        $column = (string) config('whatsapp.tenant.column', 'site_id');

        $query = WhatsAppCredential::query()->where('is_active', true);

        if ($tenantId === null) {
            $query->whereNull($column);
        } else {
            $query->where($column, $tenantId);
        }

        /** @var WhatsAppCredential|null $row */
        $row = $query->first();

        if ($row instanceof WhatsAppCredential) {
            /** @var array<string, mixed> $payload */
            $payload = (array) $row->getAttribute('payload');

            return new WhatsAppCredentials(
                token: trim((string) ($payload['token'] ?? '')),
                phoneNumberId: trim((string) $row->phone_number_id),
                graphBaseUrl: rtrim((string) $row->graph_base_url, '/'),
                graphVersion: ltrim((string) $row->graph_version, 'v'),
                defaultTemplateName: $row->default_template_name !== null && trim($row->default_template_name) !== ''
                    ? trim($row->default_template_name)
                    : null,
                defaultTemplateLanguage: trim((string) $row->default_template_language) ?: 'es',
            );
        }

        if ((bool) config('whatsapp.fallback.allow_env', false)) {
            $fallback = WhatsAppCredentials::fromEnv();

            if ($fallback->isComplete()) {
                return $fallback;
            }
        }

        return WhatsAppCredentials::empty();
    }

    public function save(
        ?int $tenantId,
        WhatsAppCredentials $credentials,
        ?int $updatedBy = null,
        bool $isActive = true,
    ): WhatsAppCredential {
        $column = (string) config('whatsapp.tenant.column', 'site_id');

        $query = WhatsAppCredential::query();

        if ($tenantId === null) {
            $query->whereNull($column);
        } else {
            $query->where($column, $tenantId);
        }

        /** @var WhatsAppCredential|null $record */
        $record = $query->first();

        if (! $record instanceof WhatsAppCredential) {
            $record = new WhatsAppCredential;
            $record->setAttribute($column, $tenantId);
        }

        $record->forceFill([
            'phone_number_id' => trim($credentials->phoneNumberId),
            'payload' => ['token' => $credentials->token],
            'graph_base_url' => rtrim($credentials->graphBaseUrl, '/'),
            'graph_version' => ltrim($credentials->graphVersion, 'v'),
            'default_template_name' => $credentials->defaultTemplateName,
            'default_template_language' => $credentials->defaultTemplateLanguage,
            'is_active' => $isActive,
            'updated_by' => $updatedBy,
        ])->save();

        return $record;
    }
}
