<?php

declare(strict_types=1);

namespace Tests\Feature\Ajustes;

use App\Filament\Clusters\Configuracion\ConfiguracionCluster;
use App\Filament\Clusters\Configuracion\Pages\AgendaSettingsPage;
use App\Filament\Clusters\Configuracion\Pages\BrandSettingsPage;
use App\Filament\Clusters\Configuracion\Pages\NotificationSettingsPage;
use App\Filament\Clusters\Configuracion\Pages\PatientSettingsPage;
use App\Filament\Clusters\Configuracion\Pages\SecuritySettingsPage;
use App\Models\User;
use App\Settings\BrandSettings;
use App\Settings\NotificationSettings;
use App\Settings\PatientSettings;
use App\Settings\SecuritySettings;
use Filament\Facades\Filament;
use Filament\Pages\SettingsPage;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  callable(): void  $test
     */
    private function enTransaccion(callable $test): void
    {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $test();
        } finally {
            $connection->rollBack();
        }
    }

    private function usuario(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }

    /**
     * @return array<string, array{class-string<SettingsPage>}>
     */
    public static function paginas(): array
    {
        return [
            'agenda' => [AgendaSettingsPage::class],
            'seguridad' => [SecuritySettingsPage::class],
            'avisos' => [NotificationSettingsPage::class],
            'marca' => [BrandSettingsPage::class],
            'pacientes' => [PatientSettingsPage::class],
        ];
    }

    public function test_hay_cinco_paginas_de_ajustes_en_el_cluster_configuracion(): void
    {
        foreach (self::paginas() as $nombre => [$page]) {
            $this->assertTrue(
                is_subclass_of($page, SettingsPage::class),
                "La página de {$nombre} debe extender SettingsPage.",
            );

            $this->assertSame(
                ConfiguracionCluster::class,
                $page::getCluster(),
            );

            $this->assertStringContainsString('/admin/configuracion/', $page::getUrl());
        }
    }

    public function test_medico_y_recepcion_reciben_403_en_todas_las_paginas(): void
    {
        $this->enTransaccion(function (): void {
            foreach (['medico@sigcm.local', 'recepcion@sigcm.local'] as $email) {
                foreach (self::paginas() as $nombre => [$page]) {
                    $this->flushSession();
                    Livewire::actingAs($this->usuario($email))
                        ->test($page)
                        ->assertForbidden();
                }
            }
        });
    }

    public function test_super_admin_abre_las_cinco_paginas(): void
    {
        $this->enTransaccion(function (): void {
            $admin = $this->usuario('admin@sigcm.local');

            foreach (self::paginas() as $nombre => [$page]) {
                $this->flushSession();
                Livewire::actingAs($admin)->test($page)->assertOk();
            }
        });
    }

    public function test_guardar_seguridad_persiste_los_valores(): void
    {
        $this->enTransaccion(function (): void {
            Livewire::actingAs($this->usuario('admin@sigcm.local'))
                ->test(SecuritySettingsPage::class)
                ->fillForm([
                    'mfa_required_roles' => ['super_admin'],
                    'require_password_on_sign' => false,
                    'signature_password_grace_minutes' => 5,
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $settings = app(SecuritySettings::class)->refresh();

            $this->assertSame(['super_admin'], $settings->mfa_required_roles);
            $this->assertFalse($settings->require_password_on_sign);
            $this->assertSame(5, $settings->signature_password_grace_minutes);
        });
    }

    public function test_guardar_avisos_persiste_los_valores(): void
    {
        $this->enTransaccion(function (): void {
            Livewire::actingAs($this->usuario('admin@sigcm.local'))
                ->test(NotificationSettingsPage::class)
                ->fillForm([
                    'database_channel_enabled' => true,
                    'notify_appointment_confirmed' => false,
                    'notify_appointment_cancelled' => true,
                    'notify_consultation_signed' => true,
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $settings = app(NotificationSettings::class)->refresh();

            $this->assertFalse($settings->notify_appointment_confirmed);
            $this->assertTrue($settings->notify_consultation_signed);
            $this->assertTrue($settings->database_channel_enabled);
        });
    }

    public function test_guardar_marca_persiste_los_valores(): void
    {
        $this->enTransaccion(function (): void {
            Livewire::actingAs($this->usuario('admin@sigcm.local'))
                ->test(BrandSettingsPage::class)
                ->fillForm([
                    'name' => 'Centro Médico Norte',
                    'logo_path' => 'img/logo-norte.svg',
                    'favicon_path' => null,
                    'primary_color' => '#1d4ed8',
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $settings = app(BrandSettings::class)->refresh();

            $this->assertSame('Centro Médico Norte', $settings->name);
            $this->assertSame('img/logo-norte.svg', $settings->logo_path);
            $this->assertSame('#1d4ed8', $settings->primary_color);
        });
    }

    public function test_guardar_pacientes_persiste_los_tipos_de_documento(): void
    {
        $this->enTransaccion(function (): void {
            Livewire::actingAs($this->usuario('admin@sigcm.local'))
                ->test(PatientSettingsPage::class)
                ->fillForm([
                    'document_types' => ['CI', 'PASAPORTE', 'CE'],
                    'require_document' => true,
                ])
                ->call('save')
                ->assertHasNoFormErrors();

            $settings = app(PatientSettings::class)->refresh();

            $this->assertSame(['CI', 'PASAPORTE', 'CE'], $settings->document_types);
            $this->assertTrue($settings->require_document);
        });
    }
}
