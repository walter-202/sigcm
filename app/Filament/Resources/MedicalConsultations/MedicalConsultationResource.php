<?php

namespace App\Filament\Resources\MedicalConsultations;

use App\Actions\Cobros\CrearCobroManual;
use App\Enums\ConsultationStatus;
use App\Enums\EpisodeStatus;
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
use App\Models\CareEpisode;
use App\Models\Charge;
use App\Models\MedicalConsultation;
use App\Models\Service;
use App\Policies\MedicalConsultationPolicy;
use App\Services\SigcmDatabaseService;
use App\Support\Database\PostgresErrorTranslator;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;
use Throwable;
use UnitEnum;
use Walter\Cobros\CobrosServiceProvider;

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
        return parent::canEdit($record)
            && $record instanceof MedicalConsultation
            && $record->status !== ConsultationStatus::Signed;
    }

    public static function canDelete(Model $record): bool
    {
        return parent::canDelete($record)
            && $record instanceof MedicalConsultation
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
            'appointment',
            'observations',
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
     * Acción compartida para firmar una consulta en borrador y abrir o continuar un episodio clínico.
     */
    /**
     * ¿Se puede ofrecer «generar cobro» al firmar? Solo si la consulta no tiene
     * cita (consulta directa) y todavía no existe un cobro que la cubra.
     */
    public static function canOfferCharge(MedicalConsultation $record): bool
    {
        if ($record->getAttribute('appointment_id') !== null) {
            return false;
        }

        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        return ! $chargeModel::query()
            ->withoutGlobalScopes()
            ->where('reference', 'CONSULTA-'.$record->getKey())
            ->exists();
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
            ->modalHeading('Confirmar firma definitiva de la consulta')
            ->modalDescription('Al firmar la nota clínica pasará a estado inmutable, se asegurará la historia clínica del paciente y se vinculará al episodio correspondiente.')
            ->schema([
                // P0-C: si la consulta no vino de una cita y no tiene cobro, se
                // ofrece generarlo con un servicio y el precio de la sede activa.
                Select::make('service_id')
                    ->label(__('caja.fields.service'))
                    ->options(fn (): array => Service::query()
                        ->where('is_active', true)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->all())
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
                    ->options(fn (MedicalConsultation $record): array => CareEpisode::query()
                        ->whereHas('clinicalRecord', fn (Builder $query): Builder => $query->where('patient_id', $record->patient_id))
                        ->where('status', EpisodeStatus::Active->value)
                        ->orderByDesc('opened_at')
                        ->pluck('title', 'id')
                        ->all())
                    ->placeholder('Abrir nuevo episodio clínico')
                    ->nullable(),
                TextInput::make('episode_title')
                    ->label(__('sigcm.fields.episode_title'))
                    ->default('Episodio clínico ambulatorio')
                    ->required()
                    ->maxLength(180),
            ])
            ->action(function (MedicalConsultation $record, array $data, SigcmDatabaseService $service): void {
                try {
                    $episodeId = filled($data['care_episode_id'] ?? null)
                        ? (int) $data['care_episode_id']
                        : null;

                    $service->firmarConsultaExistente(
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
}
