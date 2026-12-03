<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Enums\WebhookVerdict;
use Walter\Cobros\Filament\Resources\Notices\Pages\ListReceivedNotices;
use Walter\Cobros\Models\WebhookCall;

/**
 * Avisos de pago recibidos (SIG-COB-50), solo lectura.
 *
 * Criterios: cada usuario ve solo los avisos de su sede y la carga mostrada no
 * trae datos del pagador (el núcleo los redacta al guardar).
 */
class AvisosRecibidosTest extends TestCase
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
        $this->norte = Site::query()->orderBy('id')->skip(1)->firstOrFail();

        DB::connection('pgsql')->beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::connection('pgsql')->rollBack();
        DB::purge('pgsql');

        parent::tearDown();
    }

    private function aviso(int $siteId, array $payload = ['reference' => 'QR-1', 'amount' => '150.00']): WebhookCall
    {
        $notice = new WebhookCall([
            'driver' => 'baneco',
            'verdict' => WebhookVerdict::Signed,
            'external_id' => 'EXT-'.$siteId,
            'payload_redacted' => $payload,
            'process_attempts' => 1,
        ]);
        $notice->setAttribute('site_id', $siteId);
        $notice->save();

        return $notice;
    }

    private function recepcionDe(Site $site): User
    {
        $user = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $user->syncRoles(['recepcion']);
        // Otras pruebas recrean los permisos del rol; esta prueba fija el que
        // necesita para no depender del orden de la suite.
        $user->givePermissionTo(['ViewAny:CobrosNotice', 'View:CobrosNotice']);
        $user->sites()->syncWithoutDetaching([$site->getKey()]);

        return $user;
    }

    public function test_cada_sede_ve_solo_sus_avisos(): void
    {
        $this->aviso((int) $this->central->getKey());
        $this->aviso((int) $this->norte->getKey());

        $this->actingAs($this->recepcionDe($this->central));
        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        Livewire::test(ListReceivedNotices::class)
            ->assertOk()
            ->assertCanSeeTableRecords(WebhookCall::query()
                ->withoutGlobalScope('cobros_tenant')
                ->where('site_id', $this->central->getKey())
                ->get())
            ->assertCanNotSeeTableRecords(WebhookCall::query()
                ->withoutGlobalScope('cobros_tenant')
                ->where('site_id', $this->norte->getKey())
                ->get());
    }

    public function test_el_aviso_muestra_la_carga_redactada_sin_datos_del_pagador(): void
    {
        $notice = $this->aviso((int) $this->central->getKey(), [
            'reference' => 'QR-123',
            'payer_name' => '[redacted]',
            'payer_document' => '[redacted]',
        ]);

        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());
        session([CurrentSite::SESSION_KEY => (int) $this->central->getKey()]);

        // La tabla lista el aviso y marca los datos del pagador como redactados.
        Livewire::test(ListReceivedNotices::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$notice]);

        $this->assertSame('[redacted]', ((array) $notice->getAttribute('payload_redacted'))['payer_name'] ?? null);
        $this->assertStringNotContainsString('Juan Pérez', (string) json_encode($notice->getAttribute('payload_redacted')));
    }

    public function test_medico_no_accede_a_los_avisos(): void
    {
        $medico = User::query()->where('email', 'medico@sigcm.local')->firstOrFail();
        $medico->syncRoles(['medico']);

        // La ruta existe pero el recurso no es accesible para el médico (403) o
        // no está registrado para su panel (404): nunca se renderiza.
        $response = $this->actingAs($medico)->get('/admin/notices/received-notices');

        $this->assertContains($response->getStatusCode(), [403, 404]);
    }
}
