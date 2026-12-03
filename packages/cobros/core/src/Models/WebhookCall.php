<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;

/**
 * Aviso recibido del banco. El payload se guarda ya redactado.
 *
 * @property int $id
 * @property string $driver
 * @property string|null $external_id
 * @property WebhookVerdict $verdict
 * @property array<string, mixed>|null $payload_redacted
 * @property int|null $payment_id
 * @property int $process_attempts
 * @property string|null $error
 * @property Carbon|null $processed_at
 */
class WebhookCall extends Model
{
    use HasCobrosTenant;

    protected $table = 'cobros_webhook_calls';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'verdict' => WebhookVerdict::class,
            'payload_redacted' => 'array',
            'processed_at' => 'datetime',
            'process_attempts' => 'integer',
        ];
    }
}
