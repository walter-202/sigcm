<?php

namespace App\Providers;

use App\Contracts\ClinicalNotifier;
use App\Models\Appointment;
use App\Models\CareEpisode;
use App\Models\ClinicalDocument;
use App\Models\ClinicalRecord;
use App\Models\ConsultationAmendment;
use App\Models\DiagnosticReport;
use App\Models\MedicalConsultation;
use App\Models\Patient;
use App\Models\PatientAllergy;
use App\Models\PatientCondition;
use App\Models\Prescription;
use App\Observers\PostgresAuditActorObserver;
use App\Support\Appointments\DisponibilidadAgenda;
use App\Support\Notifications\FilamentClinicalNotifier;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Walter\Waitlist\Contracts\SlotAvailabilityChecker;
use Walter\Waitlist\Events\WaitlistSlotOffered;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(SlotAvailabilityChecker::class, DisponibilidadAgenda::class);
        $this->app->singleton(ClinicalNotifier::class, FilamentClinicalNotifier::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        Event::listen(WaitlistSlotOffered::class, static function (WaitlistSlotOffered $event): void {
            rescue(fn () => app(FilamentClinicalNotifier::class)->waitlistOffered($event));
        });

        FilamentTimezone::set(config('app.timezone'));

        $auditedModels = [
            Patient::class,
            Appointment::class,
            MedicalConsultation::class,
            ClinicalRecord::class,
            CareEpisode::class,
            PatientAllergy::class,
            PatientCondition::class,
            Prescription::class,
            DiagnosticReport::class,
            ClinicalDocument::class,
            ConsultationAmendment::class,
        ];

        foreach ($auditedModels as $modelClass) {
            $modelClass::observe(PostgresAuditActorObserver::class);
        }
    }
}
