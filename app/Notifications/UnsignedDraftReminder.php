<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\ConsultationStatus;
use App\Models\MedicalConsultation;
use App\Models\User;
use App\Support\Settings\SettingsReader;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Database\Query\Builder;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;

final class UnsignedDraftReminder extends DatabaseNotification
{
    /** @param array<string, mixed> $message */
    public function __construct(array $message, private readonly int $consultationId)
    {
        parent::__construct($message + ['unsigned_draft_id' => $consultationId]);
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(User $recipient): array
    {
        return [(new WithoutOverlapping("draft:{$recipient->id}:{$this->consultationId}"))->expireAfter(60)];
    }

    // El trabajador puede procesar varias ejecuciones horarias juntas.
    public function shouldSend(User $recipient): bool
    {
        $settings = app(SettingsReader::class);

        return $recipient->is_active
            && $settings->databaseNotificationsEnabled()
            && $settings->notifyUnsignedDraft24h()
            && ! self::recentlySent($recipient, $this->consultationId, $this->data['title'])
            && MedicalConsultation::query()->whereKey($this->consultationId)
                ->where('status', ConsultationStatus::Draft->value)
                ->whereRelation('doctor', 'user_id', $recipient->id)
                ->exists();
    }

    public static function recentlySent(User $recipient, int $id, string $title): bool
    {
        return DB::table('notifications')
            ->where('notifiable_type', $recipient->getMorphClass())
            ->where('notifiable_id', $recipient->id)
            ->where('created_at', '>', now()->subHours(24))
            ->where(function (Builder $query) use ($id, $title): void {
                $query->whereRaw("data::jsonb->>'unsigned_draft_id' = ?", [(string) $id])
                    // Compatibilidad con los avisos ya entregados por 7A.
                    ->orWhereRaw("(data::jsonb->>'title' = ? AND data::jsonb->>'body' LIKE ?)", [$title, "%#{$id} (%"]);
            })
            ->exists();
    }
}
