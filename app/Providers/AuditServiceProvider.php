<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\CarePlan;
use App\Models\CarePlanActivity;
use App\Models\ClinicalObservation;
use App\Models\ClinicalOrder;
use App\Models\ConsultationDiagnosis;
use App\Models\Doctor;
use App\Models\FollowUpPlan;
use App\Models\PatientMedication;
use App\Models\Referral;
use App\Models\User;
use App\Observers\PostgresAuditActorObserver;
use App\Support\Audit\AuditActorSession;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Propaga el actor autenticado a PostgreSQL para que los triggers de auditoría
 * registren la autoría de los cambios clínicos, de usuarios y de RBAC.
 */
class AuditServiceProvider extends ServiceProvider
{
    /**
     * @var array<int, class-string<Model>>
     */
    private const AUDITED_MODELS = [
        PatientMedication::class,
        ClinicalOrder::class,
        Referral::class,
        FollowUpPlan::class,
        CarePlan::class,
        CarePlanActivity::class,
        ClinicalObservation::class,
        ConsultationDiagnosis::class,
        User::class,
        Doctor::class,
    ];

    public function boot(): void
    {
        foreach (self::AUDITED_MODELS as $modelClass) {
            $modelClass::observe(PostgresAuditActorObserver::class);
        }

        // Las tablas pivote de Spatie (model_has_roles, role_has_permissions) se
        // escriben sin pasar por un modelo, así que el actor se fija al autenticarse.
        Event::listen([Login::class, Authenticated::class], function (Login|Authenticated $event): void {
            AuditActorSession::bind($event->user?->getAuthIdentifier());
        });
    }
}
