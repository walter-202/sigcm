<?php

namespace App\Models;

use Database\Factories\AuditEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Lang;

/**
 * @property string|null $entity_name
 * @property array<string, mixed>|null $changed_fields
 * @property-read string $entity_label
 */
#[Fillable([
    'actor_user_id',
    'entity_name',
    'entity_id',
    'operation',
    'changed_fields',
    'occurred_at',
])]
class AuditEvent extends Model
{
    /** @use HasFactory<AuditEventFactory> */
    use HasFactory;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changed_fields' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * `entity_name` guarda el nombre crudo de la tabla; la UI muestra la etiqueta en español.
     */
    protected function entityLabel(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                $key = "sigcm.audit.entities.{$this->entity_name}";

                return blank($this->entity_name) ? '-' : (Lang::has($key) ? __($key) : (string) $this->entity_name);
            },
        );
    }
}
