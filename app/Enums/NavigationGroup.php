<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Grupos de navegación del panel.
 *
 * Agrupan los módulos en el menú lateral sin cambiar las URLs (`/admin/...`).
 * Los clusters reales de Filament llegan en la Ola 2 junto con #35; entonces
 * este enum se convierte en la lista de clusters y las rutas pasan a colgar de
 * ellos.
 *
 * Sin icono a propósito: los ítems del menú ya llevan icono y Filament no admite
 * icono en el grupo y en sus ítems a la vez. El orden de los grupos lo fija
 * `Panel::navigationGroups()` en `AdminPanelProvider` (carril B).
 */
enum NavigationGroup: string implements HasLabel
{
    case Agenda = 'agenda';
    case ClinicalCare = 'clinical_care';
    case Billing = 'billing';
    case Security = 'security';

    public function getLabel(): string
    {
        return __("panel.clusters.{$this->value}");
    }
}
