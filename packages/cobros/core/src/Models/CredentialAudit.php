<?php

declare(strict_types=1);

namespace Walter\Cobros\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rastro de creación, rotación o borrado de credenciales.
 *
 * No guarda el secreto ni el payload: solo la acción, el actor, la IP y las
 * huellas anterior y nueva.
 */
class CredentialAudit extends Model
{
    public const string ACTION_CREATED = 'created';

    public const string ACTION_ROTATED = 'rotated';

    public const string ACTION_CLEARED = 'cleared';

    protected $table = 'cobros_credential_audits';

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<Credential, $this>
     */
    public function credential(): BelongsTo
    {
        return $this->belongsTo(Credential::class, 'credential_id');
    }
}
