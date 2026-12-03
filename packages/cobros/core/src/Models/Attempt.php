<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;

/**
 * Intento de llamada al banco, con request y response redactados.
 */
class Attempt extends Model
{
    use HasCobrosTenant;

    protected $table = 'cobros_attempts';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'request_redacted' => 'array',
            'response_redacted' => 'array',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        /** @var BelongsTo<Payment, $this> $relation */
        $relation = $this->belongsTo(Payment::class, 'payment_id');

        return $relation;
    }
}
