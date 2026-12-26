<?php

declare(strict_types=1);

namespace App\Filament\Resources\Patients\RelationManagers;

use App\Actions\Clinical\RevocarConsentimiento;
use App\Filament\Resources\Patients\RelationManagers\Concerns\AuditsClinicalRelationReads;
use App\Models\Patient;
use App\Models\PatientConsent;
use App\Models\User;
use App\Policies\PatientConsentPolicy;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class ConsentsRelationManager extends RelationManager
{
    use AuditsClinicalRelationReads;

    protected static string $relationship = 'consents';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('consent_ui.tab');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Patient && Auth::user() instanceof User
            && app(PatientConsentPolicy::class)->viewAny(Auth::user())
            && Auth::user()->can('view', $ownerRecord);
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->columns(2)->components([
            TextEntry::make('template.title')->label(__('consent_ui.title')),
            TextEntry::make('template_version')->label(__('consent_ui.version')),
            TextEntry::make('template_body')->state(fn (PatientConsent $record): string => $record->template()->value('body'))->label(__('consent_ui.body'))->columnSpanFull(),
            TextEntry::make('signed_at')->label(__('consent_ui.date'))->dateTime('d/m/Y H:i'),
            TextEntry::make('recordedBy.name')->label(__('consent_ui.author')),
            TextEntry::make('signer')->label(__('consent_ui.signer'))->formatStateUsing(fn (string $state): string => __("consents.signers.$state")),
            TextEntry::make('representative_name')->label(__('consent_ui.name'))->placeholder('—'),
            TextEntry::make('representative_document')->label(__('consent_ui.document'))->placeholder('—'),
            TextEntry::make('relationship')->label(__('consent_ui.relationship'))->placeholder('—'),
            TextEntry::make('clinical_document_id')->label(__('consent_ui.scan'))->placeholder('—'),
            TextEntry::make('order.title')->label(__('consent_ui.order'))->placeholder('—'),
            TextEntry::make('revoked_at')->label(__('consent_ui.revoked_at'))->dateTime('d/m/Y H:i')->placeholder('—'),
            TextEntry::make('revokedBy.name')->label(__('consent_ui.revoked_by'))->placeholder('—'),
            TextEntry::make('revocation_reason')->label(__('consent_ui.reason'))->columnSpanFull()->placeholder('—'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(function (Builder $query): Builder {
            abort_unless(static::canViewForRecord($this->getOwnerRecord(), $this->getPageClass()), 403);

            return $query->with(['template:id,title,code', 'patient', 'consultation'])
                ->when(! Auth::user()->can('View:MedicalConsultation'), fn (Builder $q) => $q->whereNull('consultation_id'));
        })->defaultSort('id', 'desc')->columns([
            TextColumn::make('signed_at')->label(__('consent_ui.date'))->dateTime('d/m/Y H:i'),
            TextColumn::make('consent_type')->label(__('consent_ui.type'))->badge()
                ->formatStateUsing(fn (string $state): string => __("consents.types.$state")),
            TextColumn::make('template.title')->label(__('consent_ui.template'))->wrap()
                ->description(fn (PatientConsent $record): string => $record->template->code.' v'.$record->template_version),
            TextColumn::make('consultation_id')->label(__('consent_ui.consultation'))->placeholder('—'),
            TextColumn::make('clinical_order_id')->label(__('consent_ui.order'))->placeholder('—'),
            TextColumn::make('status')->label(__('consent_ui.status'))->badge()
                ->state(fn (PatientConsent $record): string => __($record->revoked_at ? 'consent_ui.revoked' : 'consent_ui.registered'))
                ->color(fn (PatientConsent $record): string => $record->revoked_at ? 'danger' : 'gray'),
        ])->recordActions([
            ViewAction::make()->label(__('consent_ui.detail'))->modalHeading(__('consent_ui.detail'))
                ->visible(fn (PatientConsent $record): bool => app(PatientConsentPolicy::class)->view(Auth::user(), $record)),
            Action::make('revokeConsent')->label(__('consent_ui.revoke'))->color('danger')
                ->visible(fn (PatientConsent $record): bool => app(PatientConsentPolicy::class)->revoke(Auth::user(), $record))
                ->schema([Textarea::make('reason')->label(__('consent_ui.reason'))->required()->maxLength(1000)])
                ->action(function (PatientConsent $record, array $data): void {
                    app(RevocarConsentimiento::class)->handle(Auth::user(), $record, $data['reason']);
                    Notification::make()->success()->title(__('consent_ui.revoked'))->send();
                }),
        ]);
    }
}
