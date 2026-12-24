<?php

declare(strict_types=1);

namespace Walter\Waitlist\Console;

use Illuminate\Console\Command;
use Walter\Waitlist\Services\WaitlistService;

final class ProcessWaitlistCommand extends Command
{
    protected $signature = 'waitlist:process';

    protected $description = 'Expira entradas/ofertas vencidas de lista de espera y ofrece cupos liberados en orden FIFO.';

    public function handle(WaitlistService $service): int
    {
        $summary = $service->processDue();

        $this->info(sprintf(
            'Lista de espera procesada: %d vencidas, %d ofrecidas.',
            $summary['expired_past'],
            $summary['offered'],
        ));

        return self::SUCCESS;
    }
}
