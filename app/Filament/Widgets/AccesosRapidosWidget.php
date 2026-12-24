<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Filament\Pages\AgendaMedicaPage;
use App\Filament\Pages\RecepcionHoy;
use App\Filament\Resources\Appointments\AppointmentResource;
use App\Filament\Resources\AuditEvents\AuditEventResource;
use App\Filament\Resources\CashSessions\CashSessionResource;
use App\Filament\Resources\Charges\ChargeResource;
use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\Appointment;
use App\Models\AuditEvent;
use App\Models\CashSession;
use App\Models\Charge;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\User;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;

/**
 * Barra compacta de accesos rápidos en el Escritorio, generada a partir de
 * Policies y permisos Shield del usuario conectado (sin consultar roles).
 */
class AccesosRapidosWidget extends Widget
{
    protected static ?int $sort = -10;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.accesos-rapidos-widget';

    /**
     * @return list<array{label: string, url: string, icon: Heroicon, primary: bool}>
     */
    public function shortcuts(): array
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return [];
        }

        $items = [];
        $canCreateConsultation = $user->can('create', MedicalConsultation::class);
        $canOpenReceptionToday = RecepcionHoy::canAccess();

        if ($canOpenReceptionToday) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.reception_today'),
                'url' => RecepcionHoy::getUrl(),
                'icon' => Heroicon::OutlinedQueueList,
                'primary' => ! $canCreateConsultation,
            ];
        }

        if ($canCreateConsultation) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.new_consultation'),
                'url' => MedicalConsultationResource::getUrl('create'),
                'icon' => Heroicon::OutlinedClipboardDocumentCheck,
                'primary' => true,
            ];
        }

        if ($user->can('viewAny', Appointment::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.medical_schedule'),
                'url' => AgendaMedicaPage::getUrl(),
                'icon' => Heroicon::OutlinedCalendarDateRange,
                'primary' => false,
            ];
        }

        if ($user->can('create', Appointment::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.new_appointment'),
                'url' => AppointmentResource::getUrl('create'),
                'icon' => Heroicon::OutlinedPlusCircle,
                'primary' => false,
            ];
        }

        if ($user->can('create', Patient::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.new_patient'),
                'url' => PatientResource::getUrl('create'),
                'icon' => Heroicon::OutlinedUserPlus,
                'primary' => false,
            ];
        } elseif ($user->can('viewAny', Patient::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.patients'),
                'url' => PatientResource::getUrl('index'),
                'icon' => Heroicon::OutlinedUsers,
                'primary' => false,
            ];
        }

        if ($user->can('viewAny', CashSession::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.cash_sessions'),
                'url' => CashSessionResource::getUrl('index'),
                'icon' => Heroicon::OutlinedInboxStack,
                'primary' => false,
            ];
        } elseif ($user->can('viewAny', Charge::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.charges'),
                'url' => ChargeResource::getUrl('index'),
                'icon' => Heroicon::OutlinedBanknotes,
                'primary' => false,
            ];
        }

        if ($user->can('viewAny', AuditEvent::class)) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.audit_events'),
                'url' => AuditEventResource::getUrl('index'),
                'icon' => Heroicon::OutlinedShieldCheck,
                'primary' => false,
            ];
        }

        if (ConfiguracionCluster::canAccess()) {
            $items[] = [
                'label' => (string) __('sigcm.dashboard.quick_actions.settings'),
                'url' => ConfiguracionCluster::getUrl(),
                'icon' => Heroicon::OutlinedCog6Tooth,
                'primary' => false,
            ];
        }

        return array_slice($items, 0, 6);
    }

    public function userName(): string
    {
        $user = Auth::user();

        return $user instanceof User ? (string) $user->name : '';
    }
}
