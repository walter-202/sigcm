<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Siat\Data\SiatBuyer;
use Walter\Cobros\Siat\Data\SiatEmitRequest;
use Walter\Cobros\Siat\Data\SiatHospitalMetadata;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Services\SiatInvoiceService;

/**
 * Emisión asíncrona en cola con reintentos sin afectar el cobro ya pagado.
 */
final class EmitSiatInvoiceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    /**
     * @param  list<SiatInvoiceItem>  $items
     */
    public function __construct(
        public readonly int $chargeId,
        public readonly SiatBuyer $buyer,
        public readonly array $items = [],
        public readonly string $issuedBy = 'caja',
        public readonly ?int $emittedByUserId = null,
        public readonly string $issuerAddress = '',
        public readonly string $issuerPhone = '0',
        public readonly ?PaymentMethod $paymentMethod = null,
        public readonly ?SiatSector $sector = null,
        public readonly ?SiatHospitalMetadata $hospitalMetadata = null,
        public readonly ?string $environment = null,
    ) {
        $this->tries = max(1, (int) config('cobros-siat.queue.tries', 3));

        $connection = config('cobros-siat.queue.connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }

        $queue = config('cobros-siat.queue.queue');
        if (is_string($queue) && $queue !== '') {
            $this->onQueue($queue);
        }
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        /** @var list<int> $backoff */
        $backoff = array_values(array_map('intval', (array) config('cobros-siat.queue.backoff', [30, 120, 300])));

        return $backoff;
    }

    public function handle(SiatInvoiceService $service): void
    {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var Charge $charge */
        $charge = $chargeModel::query()
            ->withoutGlobalScopes()
            ->whereKey($this->chargeId)
            ->firstOrFail();

        $service->emit(new SiatEmitRequest(
            charge: $charge,
            buyer: $this->buyer,
            items: $this->items,
            issuedBy: $this->issuedBy,
            emittedByUserId: $this->emittedByUserId,
            issuerAddress: $this->issuerAddress,
            issuerPhone: $this->issuerPhone,
            paymentMethod: $this->paymentMethod,
            sector: $this->sector,
            hospitalMetadata: $this->hospitalMetadata,
            environment: $this->environment,
        ));
    }
}
