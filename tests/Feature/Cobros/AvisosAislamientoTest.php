<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Filament\Resources\Notices\Pages\ListReceivedNotices;
use Walter\Cobros\Models\WebhookCall;

/**
 * Regresiones B3/B4 de la ronda 1 (SIG-COB-50): aislamiento por sede de los
 * avisos, lista blanca del payload y matriz de permisos del seeder.
 */
class AvisosAislamientoTest extends TestCase
{
    private Site $central;

    private Site $norte;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->central = Site::query()->orderBy('id')->firstOrFail();
        $this->norte = Site::query()->whereKeyNot($this->central->id)->firstOrFail();

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function aviso(?int $siteId, array $payload = ['qrId' => 'QR-1', 'amount' => '150.00'], string $error = ''): WebhookCall
    {
        $notice = new WebhookCall([
            'driver' => 'baneco',
            'verdict' => WebhookVerdict::Signed,
            'external_id' => 'EXT-'.($siteId ?? 'null'),
            'payload_redacted' => $payload,
            'process_attempts' => 1,
            'error' => $error,
        ]);
        $notice->setAttribute('site_id', $siteId);
        $notice->save();

        return $notice;
    }

    private function usuarioDeSede(string $email, Site $site): User
    {
        /** @var User $user */
        $user = User::query()->where('email', $email)->firstOrFail();
        $user->syncRoles(['recepcion']);
        $user->givePermissionTo(['ViewAny:CobrosNotice', 'View:CobrosNotice']);
        $user->sites()->sync([$site->getKey()]);

        return $user;
    }

    public function test_b3_usuario_de_sede_a_solo_ve_sus_avisos_y_no_abre_el_de_b(): void
    {
        $avisoA = $this->aviso((int) $this->central->getKey());
        $avisoB = $this->aviso((int) $this->norte->getKey());

        $user = $this->usuarioDeSede('recepcion@sigcm.local', $this->central);
        $this->actingAs($user);
        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        $component = Livewire::test(ListReceivedNotices::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$avisoA])
            ->assertCanNotSeeTableRecords([$avisoB]);

        $this->assertStringNotContainsString((string) $avisoB->getAttribute('external_id'), $component->html());

        // La ficha del aviso de otra sede responde 404.
        $this->actingAs($user)
            ->get('/admin/notices/received-notices/'.$avisoB->getKey())
            ->assertNotFound();
    }

    public function test_b3_super_admin_en_todas_ve_ambos_y_tambien_los_avisos_sin_sede(): void
    {
        $avisoA = $this->aviso((int) $this->central->getKey());
        $avisoB = $this->aviso((int) $this->norte->getKey());
        $sinSede = $this->aviso(null);

        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $admin->syncRoles(['super_admin']);

        $this->actingAs($admin);
        session()->forget(CurrentSite::SESSION_KEY);

        Livewire::test(ListReceivedNotices::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$avisoA, $avisoB, $sinSede]);
    }

    public function test_b3_aviso_sin_sede_no_se_ve_con_sede_asignada(): void
    {
        $sinSede = $this->aviso(null);

        $user = $this->usuarioDeSede('recepcion@sigcm.local', $this->central);
        $this->actingAs($user);
        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        Livewire::test(ListReceivedNotices::class)
            ->assertOk()
            ->assertCanNotSeeTableRecords([$sinSede]);
    }

    public function test_b3_el_detalle_no_pinta_datos_del_pagador_ni_el_error_crudo(): void
    {
        $aviso = $this->aviso((int) $this->central->getKey(), [
            'qrId' => 'QR-OK',
            'transactionId' => 'TX-9',
            'amount' => '180.00',
            'currency' => 'BOB',
            'status' => 'PAID',
            'payerName' => 'Juan Pérez',
            'documentNumber' => '12345678',
            'email' => 'juan@example.test',
            'phone' => '77712345',
            'account' => '1234567890',
            'bankMessage' => 'texto crudo del banco',
        ], 'HTTP 401 with password=super-secreta y token abc.def');

        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $admin->syncRoles(['super_admin']);

        $this->actingAs($admin);
        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        $html = $this->get('/admin/notices/received-notices/'.$aviso->getKey())
            ->assertOk()
            ->getContent();

        $this->assertIsString($html);

        foreach (['QR-OK', 'TX-9', '180.00'] as $visible) {
            $this->assertStringContainsString($visible, $html);
        }

        foreach (['Juan Pérez', '12345678', 'juan@example.test', '77712345', '1234567890', 'texto crudo del banco', 'super-secreta'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }
    }

    public function test_b4_el_seeder_devuelve_los_permisos_de_cobros_y_es_idempotente(): void
    {
        // El seeder corre dos veces: la segunda no debe cambiar nada.
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(RolesAndPermissionsSeeder::class);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $recepcion->syncRoles(['recepcion']);
        $this->assertTrue($recepcion->can('ViewAny:CobrosNotice'));
        $this->assertTrue($recepcion->can('View:CobrosNotice'));
        $this->assertFalse($recepcion->can('ViewAny:CobrosCredential'));
        $this->assertFalse($recepcion->can('Update:CobrosCredential'));

        $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
        $admin->syncRoles(['super_admin']);

        foreach ([
            'ViewAny:CobrosCredential', 'Update:CobrosCredential', 'Delete:CobrosCredential', 'Test:CobrosCredential',
            'ViewAny:CobrosNotice', 'View:CobrosNotice',
        ] as $permission) {
            $this->assertTrue($admin->can($permission), "super_admin debe tener {$permission}.");
        }

        $role = Role::query()->where('name', 'recepcion')->firstOrFail();
        $this->assertSame(
            $role->permissions()->where('name', 'like', '%CobrosCredential%')->count(),
            0,
            'Recepción no debe recibir permisos de credenciales.',
        );
    }
}
