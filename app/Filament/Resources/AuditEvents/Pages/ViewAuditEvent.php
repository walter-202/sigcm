<?php

namespace App\Filament\Resources\AuditEvents\Pages;

use App\Filament\Resources\AuditEvents\AuditEventResource;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

class ViewAuditEvent extends ViewRecord
{
    protected static string $resource = AuditEventResource::class;

    /**
     * «Ver evento de auditoría» en vez de «Ver Evento De Auditoría».
     *
     * El título por omisión de Filament aplica `ucwords()` a la etiqueta del
     * modelo y convierte la frase en mayúsculas de titular; además la etiqueta
     * del recurso empieza en mayúscula, que no corresponde tras «Ver». El texto
     * se toma de su propia clave en ambos puntos de entrada.
     */
    public function getTitle(): string|Htmlable
    {
        return __('sigcm.audit.view_title');
    }

    public function getHeading(): string|Htmlable|null
    {
        return $this->getTitle();
    }
}
