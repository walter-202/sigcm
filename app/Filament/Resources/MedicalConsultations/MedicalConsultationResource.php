<?php

namespace App\Filament\Resources\MedicalConsultations;

use App\Actions\Clinical\FirmarConsulta;
use App\Actions\Cobros\CrearCobroManual;
use App\Enums\ConsultationStatus;
use App\Enums\NavigationGroup;
use App\Filament\Resources\MedicalConsultations\Pages\CreateMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\Pages\EditMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\Pages\ListMedicalConsultations;
use App\Filament\Resources\MedicalConsultations\Pages\ViewMedicalConsultation;
use App\Filament\Resources\MedicalConsultations\RelationManagers\AmendmentsRelationManager;
use App\Filament\Resources\MedicalConsultations\RelationManagers\ClinicalOrdersRelationManager;
use App\Filament\Resources\MedicalConsultations\RelationManagers\OriginatedFollowUpPlansRelationManager;
use App\Filament\Resources\MedicalConsultations\RelationManagers\PrescriptionsRelationManager;
use App\Filament\Resources\MedicalConsultations\RelationManagers\ReferralsRelationManager;
use App\Filament\Resources\MedicalConsultations\Schemas\MedicalConsultationForm;
use App\Filament\Resources\MedicalConsultations\Schemas\MedicalConsultationInfolist;
use App\Filament\Resources\MedicalConsultations\Tables\MedicalConsultationsTable;
use App\Models\ClinicalOrder;
use App\Models\ConsultationDiagnosis;
use App\Models\MedicalConsultation;
use App\Models\Prescription;
use App\Models\User;
use App\Policies\MedicalConsultationPolicy;
use App\Queries\ConsultaFirmaOpcionesQuery;
use App\Support\Database\PostgresErrorTranslator;
use App\Support\Security\SignatureReauthGuard;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

class MedicalConsultationResource extends Resource
{
    protected static ?string $model = MedicalConsultation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static ?string $modelLabel = null;

    protected static ?string $pluralModelLabel = null;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return NavigationGroup::ClinicalCare;
    }

    public static function getModelLabel(): string
    {
        return __('panel.resources.medical_consultation');
    }

    public static function getPluralModelLabel(): string
    {
        return __('panel.resources.medical_consultations');
    }

    protected static ?int $navigationSort = 3;

    public static function getNavigationLabel(): string
    {
        return __('sigcm.nav.consultations');
    }

    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record) && self::isEditableRecord($record);
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record) && self::isEditableRecord($record);
    }

    private static function isEditableRecord(Model $record): bool
    {
        return $record instanceof MedicalConsultation
            && $record->status !== ConsultationStatus::Signed;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return MedicalConsultationForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return MedicalConsultationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MedicalConsultationsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            PrescriptionsRelationManager::class,
            ClinicalOrdersRelationManager::class,
            ReferralsRelationManager::class,
            OriginatedFollowUpPlansRelationManager::class,
            AmendmentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMedicalConsultations::route('/'),
            'create' => CreateMedicalConsultation::route('/create'),
            'view' => ViewMedicalConsultation::route('/{record}'),
            'edit' => EditMedicalConsultation::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'patient',
            'doctor',
            'registeredBy',
            'appointment',
            'observations.observationCode',
            'diagnoses',
        ]);
    }

    /**
     * Indica si el usuario conectado puede firmar esta consulta. Se evalúa con la
     * Policy y no con `can()` porque el `Gate::before` de Shield concede todo a
     * super_admin y ocultaría la regla de firma delegada.
     */
    public static function userCanSign(MedicalConsultation $record): bool
    {
        $user = Auth::user();

        if ($user === null) {
            return false;
        }

        return MedicalConsultationPolicy::allowsSign($user, $record);
    }

    /**
     * ¿Se puede ofrecer «generar cobro» al firmar? Solo si la consulta no tiene
     * cita (consulta directa) y todavía no existe un cobro que la cubra.
     */
    public static function canOfferCharge(MedicalConsultation $record): bool
    {
        return app(ConsultaFirmaOpcionesQuery::class)->canOfferCharge($record);
    }

    /**
     * Crea el cobro pedido al firmar, sin romper la firma si el cobro falla.
     *
     * @param  array<string, mixed>  $data
     */
    private static function generarCobroSiSePidio(MedicalConsultation $record, array $data): void
    {
        $serviceId = $data['service_id'] ?? null;

        if (blank($serviceId)) {
            return;
        }

        // Defensa en servidor: el campo solo se muestra con el permiso, pero el
        // request puede venir manipulado.
        if (! (Auth::user()?->can('Create:Charge') ?? false)) {
            return;
        }

        try {
            $charge = app(CrearCobroManual::class)->forConsultation(
                patientId: (int) $record->getAttribute('patient_id'),
                serviceId: (int) $serviceId,
                consultationId: (int) $record->getKey(),
            );

            Notification::make()
                ->title(__('caja.messages.charge_created', ['amount' => $charge->amount->format()]))
                ->success()
                ->send();
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->warning()
                ->persistent()
                ->send();
        }
    }

    public static function makeSignAction(): Action
    {
        return Action::make('firmarConsulta')
            ->label(__('sigcm.consultation.actions.sign'))
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('success')
            ->visible(fn (MedicalConsultation $record): bool => $record->status === ConsultationStatus::Draft
                && self::userCanSign($record))
            ->authorize(fn (MedicalConsultation $record): bool => self::userCanSign($record))
            ->modalHeading(__('sigcm.consultation.actions.sign_heading'))
            ->modalDescription(__('sigcm.consultation.actions.sign_immutability_notice'))
            ->schema([
                Placeholder::make('sign_summary')
                    ->hiddenLabel()
                    ->content(fn (MedicalConsultation $record): View => self::signSummaryView($record)),
                // P0-C: si la consulta no vino de una cita y no tiene cobro, se
                // ofrece generarlo con un servicio y el precio de la sede activa.
                Select::make('service_id')
                    ->label(__('caja.fields.service'))
                    ->options(fn (): array => app(ConsultaFirmaOpcionesQuery::class)->activeServices())
                    ->searchable()
                    ->nullable()
                    // Crear el cobro es una capacidad de caja: el médico la
                    // necesita (`Create:Charge`) para que se le ofrezca. El
                    // permiso se comprueba, no el rol.
                    ->visible(fn (MedicalConsultation $record): bool => self::canOfferCharge($record)
                        && (Auth::user()?->can('Create:Charge') ?? false))
                    ->helperText(__('caja.messages.generate_charge_hint')),
                Select::make('care_episode_id')
                    ->label(__('sigcm.fields.care_episode'))
                    ->options(fn (MedicalConsultation $record): array => app(ConsultaFirmaOpcionesQuery::class)->activeEpisodesForPatient((int) $record->patient_id))
                    ->placeholder('Abrir nuevo episodio clínico')
                    ->nullable(),
                TextInput::make('episode_title')
                    ->label(__('sigcm.fields.episode_title'))
                    ->default('Episodio clínico ambulatorio')
                    ->required()
                    ->maxLength(180),
                TextInput::make('current_password')
                    ->label(__('sigcm.consultation.actions.sign_password_label'))
                    ->helperText(__('sigcm.consultation.actions.sign_password_helper'))
                    ->password()
                    ->revealable()
                    ->required()
                    ->rule('current_password')
                    ->visible(fn (): bool => SignatureReauthGuard::requiresPassword()),
            ])
            ->action(function (MedicalConsultation $record, array $data, FirmarConsulta $firmarConsulta): void {
                try {
                    $actor = Auth::user();

                    if ($actor instanceof User) {
                        SignatureReauthGuard::assertPasswordIfRequired(
                            $actor,
                            is_string($data['current_password'] ?? null) ? $data['current_password'] : null,
                        );
                    }

                    $episodeId = filled($data['care_episode_id'] ?? null)
                        ? (int) $data['care_episode_id']
                        : null;

                    $firmarConsulta->handle(
                        consultation: $record,
                        actorUserId: Auth::id(),
                        episodeTitle: (string) ($data['episode_title'] ?? 'Episodio clínico ambulatorio'),
                        careEpisodeId: $episodeId,
                    );

                    Notification::make()
                        ->title('Consulta firmada y expediente actualizado')
                        ->body('La nota médica fue firmada definitivamente y vinculada al expediente del paciente.')
                        ->success()
                        ->send();

                    self::generarCobroSiSePidio($record, $data);
                } catch (Throwable $exception) {
                    Notification::make()
                        ->title('No se pudo firmar la consulta')
                        ->body(app(PostgresErrorTranslator::class)->message($exception))
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    private static function signSummaryView(MedicalConsultation $record): View
    {
        $record->loadMissing(['patient', 'doctor.user', 'diagnoses', 'prescriptions.items', 'clinicalOrders']);

        $primaryDiagnoses = $record->diagnoses
            ->where('is_primary', true)
            ->map(function (ConsultationDiagnosis $dx): string {
                $code = filled($dx->code) ? "{$dx->code_system} {$dx->code}: " : '';

                return "{$code}{$dx->diagnosis_text}";
            })
            ->values()
            ->all();

        $prescriptionsSummary = $record->prescriptions
            ->map(function (Prescription $prescription): string {
                $meds = $prescription->items
                    ->pluck('medication_name')
                    ->filter()
                    ->take(3)
                    ->implode(', ');

                return filled($meds) ? $meds : "#{$prescription->id}";
            })
            ->values()
            ->all();

        $ordersSummary = $record->clinicalOrders
            ->map(fn (ClinicalOrder $order): string => filled($order->title) ? (string) $order->title : "#{$order->id}")
            ->values()
            ->all();

        $actor = Auth::user();
        $onBehalfLabel = ($actor instanceof User && $record->doctor !== null && (int) $actor->getKey() !== (int) ($record->doctor->user_id ?? 0))
            ? (string) __('sigcm.consultation.registered_on_behalf', [
                'actor' => $actor->name,
                'doctor' => $record->doctor->full_name,
            ])
            : null;

        return view('filament.components.consultation-sign-summary', [
            'patientName' => $record->patient->full_name ?? '',
            'doctorName' => $record->doctor->full_name ?? '',
            'chiefComplaint' => $record->chief_complaint,
            'primaryDiagnoses' => $primaryDiagnoses,
            'prescriptionsSummary' => $prescriptionsSummary,
            'ordersSummary' => $ordersSummary,
            'onBehalfLabel' => $onBehalfLabel,
        ]);
    }
}
