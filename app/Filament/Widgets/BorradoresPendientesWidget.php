<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Filament\Resources\MedicalConsultations\MedicalConsultationResource;
use App\Filament\Resources\Patients\PatientResource;
use App\Models\MedicalConsultation;
use App\Queries\EscritorioMedicoQuery;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Consultas clínicas en borrador pendientes de firma del médico conectado (#22).
 */
class BorradoresPendientesWidget extends TableWidget
{
    protected static ?int $sort = -2;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return app(EscritorioMedicoQuery::class)->doctorIdFor(Auth::user()) !== null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $doctorId = app(EscritorioMedicoQuery::class)->doctorIdFor(Auth::user());

                return $doctorId !== null
                    ? app(EscritorioMedicoQuery::class)->unsignedDrafts($doctorId)
                    : MedicalConsultation::query()->whereKey(-1);
            })
            ->heading(__('sigcm.medico_dashboard.drafts.heading'))
            ->description(__('sigcm.medico_dashboard.drafts.description'))
            ->poll('30s')
            ->stackedOnMobile()
            ->columns([
                TextColumn::make('occurred_at')
                    ->label(__('sigcm.fields.occurred_at'))
                    ->dateTime(),
                TextColumn::make('patient.full_name')
                    ->label(__('sigcm.fields.patient'))
                    ->color('primary')
                    ->url(fn (MedicalConsultation $record): string => PatientResource::getUrl('view', ['record' => $record->patient_id])),
                TextColumn::make('chief_complaint')
                    ->label(__('sigcm.fields.chief_complaint'))
                    ->limit(60)
                    ->wrap()
                    ->placeholder('-'),
                IconColumn::make('has_primary_diagnosis')
                    ->label(__('sigcm.medico_dashboard.columns.primary_diagnosis'))
                    ->state(fn (MedicalConsultation $record): bool => $record->diagnoses->contains('is_primary', true))
                    ->boolean(),
            ])
            ->recordActions([
                Action::make('continuarBorrador')
                    ->label(__('sigcm.actions.edit_draft'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('warning')
                    ->visible(fn (MedicalConsultation $record): bool => Auth::user()?->can('update', $record) ?? false)
                    ->url(fn (MedicalConsultation $record): string => MedicalConsultationResource::getUrl('edit', ['record' => $record])),
                Action::make('revisarYFirmar')
                    ->label(__('sigcm.medico_dashboard.actions.review_and_sign'))
                    ->icon(Heroicon::OutlinedShieldCheck)
                    ->color('success')
                    ->url(fn (MedicalConsultation $record): string => MedicalConsultationResource::getUrl('view', ['record' => $record])),
            ])
            ->emptyStateHeading(__('sigcm.medico_dashboard.drafts.empty_heading'))
            ->emptyStateDescription(__('sigcm.medico_dashboard.drafts.empty_description'));
    }
}
