<?php

declare(strict_types=1);

namespace Tests\Feature\Exportes;

use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseNotificationsTest extends TestCase
{
    public function test_el_usuario_recibe_notificaciones_en_la_tabla_notifications(): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $user = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();

            $before = $user->notifications()->count();

            Notification::make()
                ->title(__('exportaciones.notifications.export_completed'))
                ->body(__('exportaciones.notifications.export_completed_body', ['count' => '3']))
                ->sendToDatabase($user);

            $this->assertSame($before + 1, $user->notifications()->count());
            $this->assertSame(
                __('exportaciones.notifications.export_completed'),
                $user->notifications()->latest()->firstOrFail()->data['title'] ?? null,
            );
        } finally {
            $connection->rollBack();
        }
    }

    public function test_la_tabla_notifications_usa_json_en_postgresql(): void
    {
        $column = DB::connection('pgsql')
            ->selectOne("SELECT data_type FROM information_schema.columns WHERE table_name = 'notifications' AND column_name = 'data'");

        $this->assertNotNull($column);
        $this->assertSame('json', $column->data_type);
    }
}
