<?php

declare(strict_types=1);

namespace Walter\Cobros\Filament\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

interface TenantResolver
{
    public function currentId(): ?int;

    public function effectiveId(?Authenticatable $user): ?int;

    /**
     * @return array<int, string>
     */
    public function options(?Authenticatable $user): array;

    public function name(?int $siteId): string;

    public function isAll(): bool;
}
