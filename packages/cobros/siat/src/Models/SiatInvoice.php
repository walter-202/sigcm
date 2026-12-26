<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Concerns\HasCobrosTenant;
use Walter\Cobros\Money;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Enums\SiatSector;

/**
 * Registro inmutable/auditado de una emisión de factura SIAT asociada a un cobro.
 *
 * @property int $id
 * @property int|null $site_id
 * @property int $charge_id
 * @property SiatSector $sector_code
 * @property int $invoice_number
 * @property string $cuf
 * @property string $cufd
 * @property string|null $codigo_recepcion
 * @property int|null $codigo_estado
 * @property SiatInvoiceStatus $status
 * @property Carbon $issued_at
 * @property int $amount_cents
 * @property string $currency
 * @property string $buyer_document
 * @property string|null $buyer_complement
 * @property string $buyer_name
 * @property string $xml_sha256
 * @property string|null $xml_disk
 * @property string|null $xml_path
 * @property string|null $error_message
 * @property int|null $emitted_by
 * @property array<string, mixed>|null $metadata
 */
class SiatInvoice extends Model
{
    use HasCobrosTenant;

    protected $table = 'cobros_siat_invoices';

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sector_code' => SiatSector::class,
            'invoice_number' => 'integer',
            'codigo_estado' => 'integer',
            'status' => SiatInvoiceStatus::class,
            'issued_at' => 'datetime',
            'amount_cents' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Charge, $this>
     */
    public function charge(): BelongsTo
    {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var BelongsTo<Charge, $this> $relation */
        $relation = $this->belongsTo($chargeModel, 'charge_id')->withoutGlobalScopes();

        return $relation;
    }

    public function money(): Money
    {
        return new Money((int) $this->amount_cents, (string) $this->currency);
    }

    public function needsConfirmation(): bool
    {
        // Los fallos HTTP antiguos no tenían marca de recepción incierta.
        return $this->status === SiatInvoiceStatus::Pending
            || ($this->status === SiatInvoiceStatus::Failed && $this->codigo_estado === null);
    }

    public function isAccepted(): bool
    {
        return $this->status === SiatInvoiceStatus::Accepted;
    }
}
