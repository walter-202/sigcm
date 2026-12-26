<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Tests\Feature;

use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Filament\Pages\SiatCredentialsPage;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\Pages\ListSiatInvoices;
use Walter\Cobros\Siat\Filament\Resources\SiatInvoices\SiatInvoiceResource;
use Walter\Cobros\Siat\Filament\Tests\TestCase;
use Walter\Cobros\Siat\Models\SiatInvoice;
use Walter\Cobros\Siat\Support\SiatCredentialRepository;

final class SiatFilamentPluginTest extends TestCase
{
    #[Test]
    public function registra_plugin_guarda_credenciales_sin_reexponer_token_y_lista_facturas(): void
    {
        $this->actingAsAdmin();

        $panel = Filament::getCurrentPanel();
        self::assertNotNull($panel);
        self::assertTrue($panel->hasPlugin('filament-cobros-siat'));
        self::assertSame('Facturación', SiatInvoiceResource::getNavigationGroup());

        Livewire::test(SiatCredentialsPage::class)
            ->fillForm([
                'site_id' => 1,
                'environment' => 'pilot',
                'base_url' => 'https://pilotosiatservicios.impuestos.gob.bo/v2',
                'nit' => 1020304050,
                'razon_social' => 'CLINICA SIGCM SRL',
                'municipio' => 'LA PAZ',
                'codigo_sistema' => 'SYS-17',
                'sucursal' => 0,
                'punto_venta' => 0,
                'sector' => SiatSector::HospitalesClinicas->value,
                'actividad_economica' => '862000',
                'codigo_producto_sin' => '86210',
                'codigo_producto' => 'CONS',
                'unidad_medida' => 58,
                'ambiente' => SiatCredentials::AMBIENTE_PILOTO,
                'leyenda' => 'Ley N° 453',
                'token' => 'token-super-secreto',
            ])
            ->call('save')
            ->assertNotified()
            ->assertSet('hasStoredToken', true)
            ->assertSet('data.token', null);

        $stored = $this->app->make(SiatCredentialRepository::class)->forTenant(1, 'pilot');
        self::assertSame('token-super-secreto', $stored->token);
        self::assertSame(SiatSector::HospitalesClinicas, $stored->sector);

        // Guardar de nuevo con token vacío conserva el secreto previo.
        Livewire::test(SiatCredentialsPage::class)
            ->fillForm(['municipio' => 'COCHABAMBA', 'token' => ''])
            ->call('save')
            ->assertNotified();

        $reloaded = $this->app->make(SiatCredentialRepository::class)->forTenant(1, 'pilot');
        self::assertSame('token-super-secreto', $reloaded->token);
        self::assertSame('COCHABAMBA', $reloaded->municipio);

        $charge = Charge::query()->create([
            'site_id' => 1,
            'status' => ChargeState::Paid,
            'currency' => 'BOB',
            'amount_cents' => 15000,
            'paid_amount_cents' => 15000,
            'concept' => 'Consulta médica',
        ]);

        $invoice = SiatInvoice::query()->create([
            'site_id' => 1,
            'charge_id' => $charge->getKey(),
            'sector_code' => SiatSector::HospitalesClinicas,
            'invoice_number' => 1,
            'cuf' => 'CUF-UI-001',
            'cufd' => 'CUFD-UI-001',
            'status' => SiatInvoiceStatus::Accepted,
            'issued_at' => now(),
            'amount_cents' => 15000,
            'currency' => 'BOB',
            'buyer_document' => '7788990',
            'buyer_name' => 'Ana Perez',
            'xml_sha256' => str_repeat('a', 64),
        ]);

        $other = $invoice->replicate()->forceFill(['site_id' => 2, 'cuf' => 'CUF-UI-002']);
        $other->save();

        Livewire::test(ListSiatInvoices::class)
            ->assertCanNotSeeTableRecords([$other])
            ->assertCanSeeTableRecords([$invoice]);
    }

    #[Test]
    public function reconcilia_un_fallo_de_transporte_solo_por_consulta_y_advierte_si_sigue_pendiente(): void
    {
        $this->actingAsAdmin();
        Http::preventStrayRequests();
        $expires = now()->addDays(3)->toIso8601String();
        $this->app->make(SiatCredentialRepository::class)->save(1, SiatCredentials::fromArrays(
            ['token' => bin2hex(random_bytes(16))],
            [
                'base_url' => 'https://siat.example.test', 'ambiente' => SiatCredentials::AMBIENTE_PILOTO, 'nit' => 100001, 'codigo_sistema' => 'QA',
                'razon_social' => 'QA', 'municipio' => 'QA', 'actividad_economica' => '100001',
                'codigo_producto_sin' => '10000', 'leyenda' => 'QA', 'cuis' => 'QA-CUIS',
                'cuis_expires_at' => $expires, 'cufd' => 'QA-CUFD', 'cufd_control' => 'QA',
                'cufd_expires_at' => $expires,
            ],
        ));
        $charge = Charge::query()->create([
            'site_id' => 1, 'status' => ChargeState::Paid, 'currency' => 'BOB',
            'amount_cents' => 15000, 'paid_amount_cents' => 15000, 'concept' => 'Servicio QA',
        ]);
        $invoice = SiatInvoice::query()->create([
            'site_id' => 1, 'charge_id' => $charge->getKey(), 'sector_code' => SiatSector::CompraVenta,
            'invoice_number' => 1, 'cuf' => 'CUF-UI-001', 'cufd' => 'QA-CUFD', 'status' => SiatInvoiceStatus::Failed,
            'issued_at' => now(), 'amount_cents' => 15000, 'currency' => 'BOB',
            'buyer_document' => '1234567', 'buyer_name' => 'Cliente QA', 'xml_sha256' => str_repeat('a', 64),
        ]);
        $body = '<RespuestaServicioFacturacion><transaccion>true</transaccion><codigoEstado>%d</codigoEstado></RespuestaServicioFacturacion>';
        Http::fake(['siat.example.test/*' => Http::sequence()->push(sprintf($body, 901))->push(sprintf($body, 908))]);
        $page = Livewire::test(ListSiatInvoices::class);
        $page->assertSee(__('cobros-siat-filament::messages.invoices.messages.unconfirmed'))
            ->callTableAction('consult', $invoice)->assertHasNoTableActionErrors();
        $page
            ->assertNotified(Notification::make()->warning()->title(__('cobros-siat-filament::messages.invoices.messages.consulted', [
                'status' => __('cobros-siat-filament::messages.invoices.messages.unconfirmed'),
            ])));
        self::assertSame(SiatInvoiceStatus::Pending, $invoice->refresh()->status);
        $page->callTableAction('consult', $invoice)->assertHasNoTableActionErrors();
        self::assertTrue($invoice->refresh()->isAccepted());
        $page->assertTableActionHidden('consult', $invoice);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => ! str_contains($r->body(), '<siat:verificacionEstadoFactura>') || ! str_contains($r->body(), '<cuf>CUF-UI-001</cuf>'));
    }
}
