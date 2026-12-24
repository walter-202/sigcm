<?php

declare(strict_types=1);

namespace Walter\WhatsApp\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Credenciales cifradas de WhatsApp Cloud API por sede/tenant.
 *
 * @property int $id
 * @property string $phone_number_id
 * @property array{token?: string} $payload
 * @property string $graph_base_url
 * @property string $graph_version
 * @property string|null $default_template_name
 * @property string $default_template_language
 * @property bool $is_active
 * @property int|null $updated_by
 */
#[Hidden(['payload'])]
class WhatsAppCredential extends Model
{
    protected $table = 'whatsapp_credentials';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'is_active' => 'boolean',
        ];
    }
}
