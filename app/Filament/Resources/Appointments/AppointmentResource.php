<?php

namespace App\Filament\Resources\Appointments;

use App\Enums\NavigationGroup;
use App\Filament\Resources\Appointments\Actions\AppointmentActions;
use App\Filament\Resources\Appointments\Pages\CreateAppointment;
use App\Filament\Resources\Appointments\Pages\EditAppointment;
use App\Filament\Resources\Appointments\Pages\ListAppointments;
use App\Filament\Resources\Appointments\Pages\ViewAppointment;
use App\Filament\Resources\Appointments\RelationManagers\ReschedulesRelationManager;
use App\Filament\Resources\Appointments\Schemas\AppointmentForm;
use App\Filament\Resources\Appointments\Schemas\AppointmentInfolist;
use App\Filament\Resources\Appointments\Tables\AppointmentsTable;
use App\Models\Appointment;
use App\Models\Scopes\SiteScope;
use App\Support\Appointments\AppointmentScope;
use App\Support\Cobros\ChargeShortcutAction;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AppointmentResource extends Resource
{
    protected static ?string $model = Appointment::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDateRange;

    protected static ?string $modelLabel = null;

    protected static ?string $pluralModelLabel = null;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::Agenda;
    }

    public static function makeWaitlistAction(): Action
    {
        return AppointmentActions::waitlist();
    }

    public static function getModelLabel(): string
    {
        return __('panel.resources.appointment');
    }

    public static function getPluralModelLabel(): string
    {
        return __('panel.resources.appointments');
    }

    protected static ?int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('sigcm.nav.appointments');
    }

    public static function getEloquentQuery(): Builder
    {
        // Un médico ve solo sus citas (decisión P1-D): ni listado ni búsqueda
        // global le muestran la agenda de otro.
        return AppointmentScope::apply(
            parent::getEloquentQuery()
                ->with([
                    'patient',
                    'doctor',
                    'medicalConsultation',
                    'createdByUser',
                ]),
        );
    }

    /**
     * La búsqueda por URL resuelve sin el scope de sede para que una cita de otra
     * sede devuelva 403 desde la Policy en lugar de un 404 indistinguible de
     * «no existe». El listado sí queda acotado por `getEloquentQuery()`.
     */
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withoutGlobalScope(SiteScope::class);
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return AppointmentForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AppointmentInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AppointmentsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ReschedulesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAppointments::route('/'),
            'create' => CreateAppointment::route('/create'),
            'view' => ViewAppointment::route('/{record}'),
            'edit' => EditAppointment::route('/{record}/edit'),
        ];
    }

    /**
     * «Cobrar»: abre el cobro pendiente de la cita, si existe.
     */
    public static function makeChargeAction(): Action
    {
        return ChargeShortcutAction::forAppointment();
    }

    /**
     * Inicia o continúa la consulta médica vinculada a una cita vigente.
     */
    public static function makeAttendAction(): Action
    {
        return AppointmentActions::attend();
    }

    /**
     * Enlace directo hacia la consulta médica ya registrada dentro de la cita.
     */
    public static function makeViewConsultationAction(): Action
    {
        return AppointmentActions::viewConsultation();
    }

    /**
     * Cancela la cita exigiendo y guardando el motivo (misma regla que la agenda).
     */
    public static function makeCancelAction(): Action
    {
        return AppointmentActions::cancel();
    }

    /**
     * Acción compartida para reprogramar citas mediante sp_reprogramar_cita_segura.
     */
    public static function makeRescheduleAction(): Action
    {
        return AppointmentActions::reschedule();
    }
}
