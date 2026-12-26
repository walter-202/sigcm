<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Models\Charge;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Filament\Pages\SiatCredentialsPage;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\Pages\ListSiatInvoices;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\SiatInvoiceResource;
use Walter\Cobros\Siat\Models\SiatInvoice;

final class FacturasSiatPanelTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel('admin');
    }

    public function test_lectura_local_exige_sede_y_coincidencia_con_el_cobro(): void
    {
        Http::preventStrayRequests();
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());
        [$central,$norte] = Site::query()->orderBy('id')->limit(2)->pluck('id')->all();
        $visible = $this->factura($central, 1);
        $otra = $this->factura($norte, 1);
        $inconsistente = $this->factura($central, 2, sedeCobro: $norte);
        $sinSede = $this->factura(null, 3);

        $this->assertNotContains(SiatCredentialsPage::class, Filament::getPanel('admin')->getPages());
        $this->get(SiatInvoiceResource::getUrl())->assertOk()->assertSee('Selecciona una sede');
        Livewire::test(ListSiatInvoices::class)->assertCountTableRecords(0);
        app(CurrentSite::class)->set($central);
        Livewire::test(ListSiatInvoices::class)
            ->assertCanSeeTableRecords([$visible])
            ->assertCanNotSeeTableRecords([$otra, $inconsistente, $sinSede])
            ->assertTableActionDoesNotExist('consult')
            ->assertTableActionDoesNotExist('downloadXml')
            ->searchTable($otra->cuf)->assertCountTableRecords(0);

        app(CurrentSite::class)->set($norte);
        Livewire::test(ListSiatInvoices::class)
            ->assertCanSeeTableRecords([$otra])->assertCountTableRecords(1);
        Http::assertNothingSent();
    }

    public function test_filtro_por_confirmar_coincide_con_la_etiqueta_visible(): void
    {
        $this->actingAs(User::query()->where('email', 'admin@sigcm.local')->firstOrFail());
        $id = Site::query()->firstOrFail()->id;
        app(CurrentSite::class)->set($id);
        $historica = $this->factura($id, 10, SiatInvoiceStatus::Failed);
        $pendiente = $this->factura($id, 11);
        $fallida = $this->factura($id, 12, SiatInvoiceStatus::Failed);
        $fallida->update(['codigo_estado' => 999]);

        Livewire::test(ListSiatInvoices::class)
            ->filterTable('status', 'pending')
            ->assertCanSeeTableRecords([$historica, $pendiente])
            ->assertCanNotSeeTableRecords([$fallida])
            ->filterTable('status', 'failed')
            ->assertCanSeeTableRecords([$fallida])
            ->assertCanNotSeeTableRecords([$historica, $pendiente]);
    }

    /** @return list<array{string}> */
    public static function perfiles(): array
    {
        return [['recepcion'], ['medico'], ['admin_sede']];
    }

    #[DataProvider('perfiles')]
    public function test_perfiles_sin_permiso_fiscal_no_pueden_abrir_la_lista(string $rol): void
    {
        $usuario = User::factory()->create();
        $usuario->syncRoles([$rol]);
        $usuario->sites()->sync([Site::query()->firstOrFail()->id]);
        $this->actingAs($usuario);
        $this->get(SiatInvoiceResource::getUrl())->assertForbidden();
        Livewire::test(ListSiatInvoices::class)->assertForbidden();
    }

    private function factura(?int $sede, int $numero, SiatInvoiceStatus $estado = SiatInvoiceStatus::Pending, ?int $sedeCobro = null): SiatInvoice
    {
        $charge = Charge::query()->create([
            'site_id' => $sedeCobro ?? $sede, 'status' => ChargeState::Paid, 'currency' => 'BOB',
            'amount_cents' => 15000, 'paid_amount_cents' => 15000, 'concept' => 'Prueba local',
        ]);

        return SiatInvoice::query()->create([
            'site_id' => $sede, 'charge_id' => $charge->getKey(), 'invoice_number' => $numero,
            'cuf' => 'DEMO-'.$charge->getKey(), 'cufd' => 'DEMO', 'status' => $estado, 'issued_at' => now(),
            'amount_cents' => 15000, 'currency' => 'BOB', 'buyer_document' => '123456',
            'buyer_name' => 'Comprador ficticio', 'xml_sha256' => hash('sha256', 'demo'), 'xml_path' => 'demo.xml',
        ]);
    }
}
