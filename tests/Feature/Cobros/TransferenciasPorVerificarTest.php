<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Charges\ChargeResource;
use App\Filament\Resources\Charges\Pages\ListCharges;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Appointment;
use App\Models\Charge;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Settings\NotificationSettings;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Livewire\DatabaseNotifications;
use Filament\Schemas\Schema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Money;

/**
 * P1-G: transferencias por verificar visibles y avisadas.
 *
 * Recepción registra la transferencia; el administrador de la sede la encuentra
 * en «Por verificar», con el contador en el menú, el comprobante dentro del
 * modal y una notificación en la campana.
 */
class TransferenciasPorVerificarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        DB::purge('pgsql_asistente');
        Filament::setCurrentPanel('admin');

        Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00', 'America/La_Paz'));
        Storage::fake('local');
        app(CurrentSite::class)->set(null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(CurrentSite::class)->set(null);

        parent::tearDown();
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
            app(CurrentSite::class)->set(null);
            $connection->rollBack();
        }
    }

    /**
     * @return array{central: Site, norte: Site}
     */
    private function sedes(): array
    {
        $central = Site::query()->orderBy('id')->firstOrFail();
        $norte = Site::query()->whereKeyNot($central->id)->firstOrFail();

        return ['central' => $central, 'norte' => $norte];
    }

    private function usuario(string $email, string $role, Site $site): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles([$role]);
        $user->sites()->sync([$site->id]);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->refresh();
    }

    private function cobroEn(Site $site, string $price = '100.00'): Charge
    {
        $service = Service::factory()->create();
        ServicePrice::factory()->for($service)->price($price)->create(['site_id' => $site->id]);

        $appointment = Appointment::factory()->create([
            'patient_id' => Patient::query()->orderBy('id')->value('id'),
            'doctor_id' => Doctor::query()->orderBy('id')->value('id'),
            'site_id' => $site->id,
            'service_id' => $service->id,
            'status' => AppointmentStatus::Pending,
        ]);

        return app(SincronizarCobroDeCita::class)->execute($appointment);
    }

    private function transferenciaPendiente(Charge $charge, string $reference = 'TRF-PENDIENTE-1'): void
    {
        app(RegistrarPagoManual::class)->execute(
            charge: $charge,
            amount: Money::ofDecimal('100.00'),
            method: PaymentMethod::Transfer,
            reference: $reference,
            receiptPath: 'comprobantes/'.$reference.'.pdf',
        );
    }

    public function test_el_listado_tiene_una_pestana_por_verificar_con_contador(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $admin = $this->usuario('admin@sigcm.local', 'super_admin', $sedes['central']);
            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro);

            $this->actingAs($admin);

            Livewire::test(ListCharges::class)
                ->assertOk()
                ->assertSee(__('caja.charges.tabs.pending'));

            // El contador del menú cuenta los cobros con pago por verificar.
            $this->assertSame('1', ChargeResource::getNavigationBadge());
        });
    }

    public function test_la_pestana_por_verificar_deja_fuera_los_cobros_sin_pendientes(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $admin = $this->usuario('admin@sigcm.local', 'super_admin', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);
            $conPendiente = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($conPendiente);
            $sinPendiente = $this->cobroEn($sedes['central'], '60.00');

            $this->actingAs($admin);

            Livewire::test(ListCharges::class)
                ->set('activeTab', 'por_verificar')
                ->assertOk()
                ->assertCanSeeTableRecords([$conPendiente])
                ->assertCanNotSeeTableRecords([$sinPendiente]);
        });
    }

    public function test_recepcion_no_ve_la_pestana_ni_el_contador(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro);

            Livewire::test(ListCharges::class)
                ->assertOk()
                ->assertDontSee(__('caja.charges.tabs.pending'));

            $this->assertNull(ChargeResource::getNavigationBadge(), 'Sin permiso de verificar no hay contador.');
        });
    }

    public function test_se_avisa_al_verificador_de_la_sede_cuando_entra_la_transferencia(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro);

            $notifications = $adminSede->notifications()->get();

            $this->assertCount(1, $notifications, 'El administrador de la sede debe recibir el aviso.');

            $data = $notifications->first()->data;

            // Sin `format=filament` la campana no pinta el aviso: es exactamente
            // el fallo que reportó QA.
            $this->assertSame('filament', $data['format'] ?? null);
            $this->assertSame(__('caja.notifications.pending_title'), $data['title'] ?? null);
            $this->assertStringContainsString('TRF-PENDIENTE-1', (string) ($data['body'] ?? ''));

            // El aviso lleva una acción que abre el cobro.
            $actions = $data['actions'] ?? [];

            $this->assertIsArray($actions);
            $this->assertSame('abrirCobro', $actions[0]['name'] ?? null);
            $this->assertStringContainsString(
                '/charges/'.$cobro->id,
                (string) ($actions[0]['url'] ?? ''),
            );
        });
    }

    public function test_la_campana_muestra_el_aviso_al_administrador_de_la_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro, 'TRF-CAMPANA-1');

            // La campana real de Filament filtra por `data->format = filament`.
            // Antes el aviso estaba en la tabla pero decía «No hay notificaciones».
            Filament::setCurrentPanel('admin');
            $this->actingAs($adminSede->refresh());

            $bell = Livewire::test(DatabaseNotifications::class)->assertOk();

            $this->assertSame(
                1,
                $bell->instance()->getUnreadNotificationsCount(),
                'La campana debe contar el aviso pendiente.',
            );

            // El listado se pinta al abrir la campana.
            $bell->set('isOpen', true)
                ->assertSee(__('caja.notifications.pending_title'))
                ->assertSee('TRF-CAMPANA-1')
                ->assertSee(__('caja.notifications.open_charge'));
        });
    }

    public function test_se_avisa_a_quien_registro_el_pago_cuando_se_verifica(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro);

            $recepcion->notifications()->delete();

            $payment = $cobro->payments()->where('status', PaymentStatus::PendingVerification->value)->firstOrFail();

            $this->actingAs($adminSede);

            Livewire::test(ViewCharge::class, ['record' => $cobro->getRouteKey()])
                ->callAction('verificarPago', data: ['payment_id' => $payment->id])
                ->assertHasNoActionErrors();

            $this->assertSame(PaymentStatus::Completed, $payment->refresh()->status);

            $notifications = $recepcion->notifications()->get();
            $this->assertCount(1, $notifications);

            $data = $notifications->first()->data;

            $this->assertSame('filament', $data['format'] ?? null);
            $this->assertSame(__('caja.notifications.verified_title'), $data['title'] ?? null);
        });
    }

    public function test_se_avisa_a_quien_registro_el_pago_cuando_se_rechaza_con_motivo(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro, 'TRF-RECHAZO-1');

            $recepcion->notifications()->delete();

            $payment = $cobro->payments()->where('status', PaymentStatus::PendingVerification->value)->firstOrFail();

            $this->actingAs($adminSede);

            Livewire::test(ViewCharge::class, ['record' => $cobro->getRouteKey()])
                ->callAction('rechazarPago', data: [
                    'payment_id' => $payment->id,
                    'reason' => 'Comprobante ilegible',
                ])
                ->assertHasNoActionErrors();

            $this->assertSame(PaymentStatus::Rejected, $payment->refresh()->status);

            $notification = $recepcion->notifications()->first();

            $this->assertNotNull($notification);
            $this->assertSame('filament', $notification->data['format'] ?? null);
            $this->assertSame(__('caja.notifications.rejected_title'), $notification->data['title'] ?? null);
            $this->assertStringContainsString('Comprobante ilegible', (string) ($notification->data['body'] ?? ''));
        });
    }

    public function test_el_modal_de_verificar_preselecciona_el_unico_pago_y_muestra_el_comprobante(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            Storage::disk('local')->put('comprobantes/TRF-PREVIEW-1.pdf', '%PDF-1.4 fake');

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro, 'TRF-PREVIEW-1');

            $payment = $cobro->payments()->where('status', PaymentStatus::PendingVerification->value)->firstOrFail();

            $this->actingAs($adminSede);

            Livewire::test(ViewCharge::class, ['record' => $cobro->getRouteKey()])
                ->mountAction('verificarPago')
                ->assertActionDataSet(['payment_id' => $payment->id]);

            // La vista previa embebe el comprobante servido por la ruta autenticada.
            // Se evalúa el estado del componente tal como lo ve el modal.
            $component = Livewire::test(ViewCharge::class, ['record' => $cobro->getRouteKey()])
                ->mountAction('verificarPago');

            $schemaName = $component->instance()->getMountedActionSchemaName();
            $this->assertNotNull($schemaName);

            /** @var Schema $schema */
            $schema = $component->instance()->{$schemaName};
            $placeholder = $schema->getFlatComponents(withHidden: true)['receipt_preview'] ?? null;

            $this->assertInstanceOf(Placeholder::class, $placeholder);

            $html = (string) $placeholder->getContent();

            $this->assertStringContainsString(
                route('sigcm.cobros.receipt', ['payment' => $payment->getKey()]),
                $html,
                'El modal debe mostrar el comprobante para revisarlo.',
            );
            $this->assertStringContainsString('<iframe', $html, 'Un PDF se muestra embebido.');
        });
    }

    public function test_el_modal_embebe_una_imagen_de_comprobante(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            Storage::disk('local')->put('comprobantes/TRF-IMG-1.png', 'fake-image');

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);

            app(RegistrarPagoManual::class)->execute(
                charge: $cobro,
                amount: Money::ofDecimal('100.00'),
                method: PaymentMethod::Transfer,
                reference: 'TRF-IMG-1',
                receiptPath: 'comprobantes/TRF-IMG-1.png',
            );

            $payment = $cobro->payments()->where('status', PaymentStatus::PendingVerification->value)->firstOrFail();

            $this->actingAs($adminSede);

            $component = Livewire::test(ViewCharge::class, ['record' => $cobro->getRouteKey()])
                ->mountAction('verificarPago');

            $schemaName = $component->instance()->getMountedActionSchemaName();
            $this->assertNotNull($schemaName);

            /** @var Schema $schema */
            $schema = $component->instance()->{$schemaName};
            $placeholder = $schema->getFlatComponents(withHidden: true)['receipt_preview'] ?? null;

            $this->assertInstanceOf(Placeholder::class, $placeholder);

            $html = (string) $placeholder->getContent();

            $this->assertStringContainsString('<img', $html, 'Una imagen se muestra embebida.');
            $this->assertStringContainsString(route('sigcm.cobros.receipt', ['payment' => $payment->getKey()]), $html);
        });
    }

    public function test_el_administrador_de_sede_verifica_solo_en_su_sede(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcionNorte = $this->usuario('recepcion.norte@sigcm.local', 'recepcion', $sedes['norte']);
            $adminCentral = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $this->actingAs($recepcionNorte);
            app(CurrentSite::class)->set($sedes['norte']->id);

            $cobroNorte = $this->cobroEn($sedes['norte']);
            $this->transferenciaPendiente($cobroNorte, 'TRF-NORTE-1');

            $payment = $cobroNorte->payments()->where('status', PaymentStatus::PendingVerification->value)->firstOrFail();

            // El administrador de Central no verifica dinero de Norte y no
            // recibe el aviso de una sede que no es suya.
            $this->assertFalse($adminCentral->can('verify', $payment));

            $this->actingAs($adminCentral);
            app(CurrentSite::class)->set($sedes['central']->id);

            Livewire::test(ListCharges::class)->assertOk();
            $this->assertNull(ChargeResource::getNavigationBadge());
        });
    }

    public function test_pago_informado_avisa_solo_a_recepcion_de_la_sede_sin_datos_del_pago(): void
    {
        $this->enTransaccion(function (): void {
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $otraSede = $this->usuario('recepcion.norte@sigcm.local', 'recepcion', $sedes['norte']);
            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro);

            $notifications = $adminSede->notifications()->get();

            $this->assertCount(1, $notifications, 'El administrador de la sede debe recibir el aviso.');

            $this->assertSame(0, $otraSede->notifications()->count());
            $data = $recepcion->notifications()->sole()->data;
            $this->assertSame(__('caja.notifications.reported_title'), $data['title']);
            $this->assertSame(__('sigcm.notifications.view_action'), $data['actions'][0]['label']);
            $this->assertStringContainsString('/charges/'.$cobro->id, $data['actions'][0]['url']);
            $this->assertStringNotContainsString('TRF-PENDIENTE-1', $data['body']);
            $this->assertStringNotContainsString('100', $data['body']);
            $this->assertFalse($recepcion->can('Verify:Payment'));
        });
    }

    public function test_desactivar_el_aviso_a_recepcion_conserva_la_tarea_del_verificador(): void
    {
        $this->enTransaccion(function (): void {
            $settings = app(NotificationSettings::class);
            $settings->notify_payment_reported = false;
            $settings->save();
            $site = $this->sedes()['central'];
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $site);
            $admin = $this->usuario('admin@sigcm.local', 'admin_sede', $site);
            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($site->id);

            $this->transferenciaPendiente($this->cobroEn($site));

            $this->assertSame(1, $admin->notifications()->count());
            $this->assertSame(0, $recepcion->notifications()->count());
        });
    }

    public function test_canal_desactivado_no_envia_resultado(): void
    {
        $this->enTransaccion(function (): void {
            $settings = app(NotificationSettings::class);
            $settings->database_channel_enabled = false;
            $settings->save();
            $sedes = $this->sedes();
            $recepcion = $this->usuario('recepcion@sigcm.local', 'recepcion', $sedes['central']);
            $adminSede = $this->usuario('admin@sigcm.local', 'admin_sede', $sedes['central']);

            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($sedes['central']->id);

            $cobro = $this->cobroEn($sedes['central']);
            $this->transferenciaPendiente($cobro);

            $this->assertCount(0, $adminSede->notifications()->get());
            $this->assertCount(0, $recepcion->notifications()->get());

            $payment = $cobro->payments()->where('status', PaymentStatus::PendingVerification->value)->firstOrFail();

            $this->actingAs($adminSede);

            Livewire::test(ViewCharge::class, ['record' => $cobro->getRouteKey()])
                ->callAction('verificarPago', data: ['payment_id' => $payment->id])
                ->assertHasNoActionErrors();

            $this->assertSame(PaymentStatus::Completed, $payment->refresh()->status);

            $notifications = $recepcion->notifications()->get();
            $this->assertCount(0, $notifications);
        });
    }
}
