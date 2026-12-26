<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Money;
use Walter\Cobros\Siat\Data\SiatBuyer;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Data\SiatEmitRequest;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Events\SiatInvoiceEmitted;
use Walter\Cobros\Siat\Events\SiatInvoiceFailed;
use Walter\Cobros\Siat\Events\SiatInvoiceStatusUpdated;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Jobs\EmitSiatInvoiceJob;
use Walter\Cobros\Siat\Models\SiatInvoice;
use Walter\Cobros\Siat\Services\SiatInvoiceService;
use Walter\Cobros\Siat\Support\SiatCredentialRepository;
use Walter\Cobros\Siat\Tests\PilotContract;
use Walter\Cobros\Siat\Tests\TestCase;

final class SiatInvoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 10:00:00');
        Http::preventStrayRequests();
        Storage::fake('local');
    }

    #[Test]
    public function emite_factura_sector_17_obteniendo_cuis_y_cufd_y_es_idempotente(): void
    {
        Event::fake([SiatInvoiceEmitted::class]);

        $this->saveCredentialsForSite(1, SiatSector::HospitalesClinicas);
        $charge = $this->createPaidCharge(siteId: 1, amountCents: 18000);

        Http::fake([
            '*/FacturacionCodigos' => Http::sequence()
                ->push($this->cuisResponse('CUIS-DEMO-01', '2027-12-31T23:59:59'), 200, ['Content-Type' => 'text/xml'])
                ->push($this->cufdResponse('CUFD-DEMO-01', 'A19E23EF34124CD', '2027-01-01T23:59:59', 'Av. Camacho 100'), 200, ['Content-Type' => 'text/xml']),
            '*/ServicioFacturacionComputarizada' => Http::response(
                $this->recepcionResponse(908, 'VALIDADA', 'REC-SIAT-0001'),
                200,
                ['Content-Type' => 'text/xml'],
            ),
        ]);

        $service = $this->app->make(SiatInvoiceService::class);
        $request = new SiatEmitRequest(
            charge: $charge,
            buyer: new SiatBuyer(name: 'Maria Quispe', documentNumber: '7788990'),
            items: [
                new SiatInvoiceItem(
                    description: 'Consulta especializada',
                    unitPriceCents: 18000,
                    especialidad: 'Medicina Interna',
                    nroQuirofanoSalaOperaciones: 1,
                    nombreApellidoMedico: 'Dr. Jorge Arce',
                    nitDocumentoMedico: '2222222',
                ),
            ],
            issuedBy: 'recepcion.central',
        );

        $invoice = $service->emit($request);

        self::assertSame(SiatInvoiceStatus::Accepted, $invoice->status);
        self::assertSame(SiatSector::HospitalesClinicas, $invoice->sector_code);
        self::assertSame(1, $invoice->invoice_number);
        self::assertSame(908, $invoice->codigo_estado);
        self::assertSame('REC-SIAT-0001', $invoice->codigo_recepcion);
        self::assertNotNull($invoice->xml_path);
        Storage::disk('local')->assertExists((string) $invoice->xml_path);

        // Segunda llamada sobre el mismo cobro retorna la misma factura sin llamadas HTTP nuevas.
        $second = $service->emit($request);
        self::assertSame($invoice->getKey(), $second->getKey());
        Http::assertSentCount(3);
        Event::assertDispatched(SiatInvoiceEmitted::class, 1);

        // Los códigos CUIS y CUFD quedaron persistidos en las credenciales de la sede 1.
        $cached = $this->app->make(SiatCredentialRepository::class)->forTenant(1, 'pilot');
        self::assertSame('CUIS-DEMO-01', $cached->cuis);
        self::assertSame('CUFD-DEMO-01', $cached->cufd);
    }

    /** @return array<string, array{?int, ?string, ?string, PaymentMethod}> */
    public static function datosHospitalariosIncompletos(): array
    {
        return [
            'sin gabinete' => [null, 'Profesional QA', '2222222', PaymentMethod::Cash],
            'gabinete cero' => [0, 'Profesional QA', '2222222', PaymentMethod::Cash],
            'gabinete fuera de rango' => [10000, 'Profesional QA', '2222222', PaymentMethod::Cash],
            'sin profesional' => [1, null, '2222222', PaymentMethod::Cash],
            'sin documento' => [1, 'Profesional QA', null, PaymentMethod::Cash],
            'documento inválido' => [1, 'Profesional QA', '123ABC', PaymentMethod::Cash],
            'tarjeta sin número ofuscado' => [1, 'Profesional QA', '2222222', PaymentMethod::Card],
        ];
    }

    #[Test]
    #[DataProvider('datosHospitalariosIncompletos')]
    public function bloquea_sector_17_incompleto_antes_de_solicitar_codigos(?int $room, ?string $name, ?string $id, PaymentMethod $method): void
    {
        Http::fake();
        $this->saveCredentialsForSite(1, SiatSector::HospitalesClinicas);
        $request = new SiatEmitRequest(
            charge: $this->createPaidCharge(siteId: 1, amountCents: 10000),
            buyer: new SiatBuyer(name: 'Cliente QA', documentNumber: '1111111'),
            items: [new SiatInvoiceItem(
                description: 'Servicio de prueba', unitPriceCents: 10000,
                nroQuirofanoSalaOperaciones: $room, nombreApellidoMedico: $name, nitDocumentoMedico: $id,
            )],
            paymentMethod: $method,
        );
        try {
            $this->app->make(SiatInvoiceService::class)->emit($request);
            self::fail('Se aceptó una solicitud incompleta del sector 17.');
        } catch (SiatException $exception) {
            $key = $method === PaymentMethod::Card ? 'sector17_card' : 'sector17_details';
            self::assertSame(__('cobros-siat::messages.errors.'.$key), $exception->getMessage());
        }

        Http::assertNothingSent();
        self::assertSame(0, SiatInvoice::query()->count());
        self::assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function rechaza_cobro_pendiente_sin_realizar_llamadas_http(): void
    {
        $this->saveCredentialsForSite(1);

        $charge = Charge::query()->create([
            'site_id' => 1,
            'status' => ChargeState::Open,
            'currency' => 'BOB',
            'amount_cents' => 10000,
            'paid_amount_cents' => 0,
            'concept' => 'Consulta sin pagar',
        ]);

        $service = $this->app->make(SiatInvoiceService::class);

        try {
            $service->emit(new SiatEmitRequest(
                charge: $charge,
                buyer: new SiatBuyer(name: 'Luis Mamani', documentNumber: '4455667'),
            ));
            self::fail('Debió rechazar un cobro pendiente.');
        } catch (SiatException $exception) {
            self::assertStringContainsString('pagado', $exception->getMessage());
        }

        Http::assertNothingSent();
        self::assertSame(0, SiatInvoice::query()->count());
    }

    #[Test]
    public function aisla_credenciales_por_sede_y_preserva_intento_fallido_sin_alterar_cobro_pagado(): void
    {
        Event::fake([SiatInvoiceFailed::class]);

        // Sede 1 configurada; Sede 2 sin credenciales.
        $this->saveCredentialsForSite(1);
        $chargeSite2 = $this->createPaidCharge(siteId: 2, amountCents: 12000);
        $service = $this->app->make(SiatInvoiceService::class);

        try {
            $service->emit(new SiatEmitRequest(
                charge: $chargeSite2,
                buyer: new SiatBuyer(name: 'Pedro Flores', documentNumber: '6677889'),
            ));
            self::fail('La sede 2 no debería usar credenciales de la sede 1.');
        } catch (SiatException $exception) {
            self::assertStringContainsString('incompleta', $exception->getMessage());
        }

        Http::assertNothingSent();

        // Ahora simulamos un error HTTP 500 en sede 1: debe persistir factura fallida y mantener el cobro pagado.
        $chargeSite1 = $this->createPaidCharge(siteId: 1, amountCents: 12000);

        Http::fake([
            '*/FacturacionCodigos' => Http::sequence()
                ->push($this->cuisResponse('CUIS-01', '2027-12-31T23:59:59'), 200, ['Content-Type' => 'text/xml'])
                ->push($this->cufdResponse('CUFD-01', 'B29E23EF34124CD', '2027-01-01T23:59:59', 'Av. Arce 50'), 200, ['Content-Type' => 'text/xml']),
            '*/ServicioFacturacionCompraVenta' => Http::response('Service Unavailable', 503),
        ]);

        try {
            $service->emit(new SiatEmitRequest(
                charge: $chargeSite1,
                buyer: new SiatBuyer(name: 'Pedro Flores', documentNumber: '6677889'),
            ));
            self::fail('Debió propagar el fallo HTTP 503.');
        } catch (SiatException $exception) {
            self::assertStringContainsString('503', $exception->getMessage());
        }

        $failed = SiatInvoice::query()->where('charge_id', $chargeSite1->getKey())->first();
        self::assertInstanceOf(SiatInvoice::class, $failed);
        self::assertSame(SiatInvoiceStatus::Failed, $failed->status);
        self::assertTrue($chargeSite1->fresh()->isPaid());
        Event::assertDispatched(SiatInvoiceFailed::class, 1);
        self::assertTrue($failed->needsConfirmation());
        self::assertTrue($service->emit(new SiatEmitRequest(
            charge: $chargeSite1,
            buyer: new SiatBuyer(name: 'Comprador demo', documentNumber: '6677889'),
        ))->is($failed));
        Http::assertSentCount(3);
    }

    #[Test]
    public function consulta_factura_observada_y_actualiza_a_validada_sin_tocar_el_cobro(): void
    {
        Event::fake([SiatInvoiceStatusUpdated::class]);

        $this->saveCredentialsForSite(1, SiatSector::CompraVenta);
        $charge = $this->createPaidCharge(siteId: 1, amountCents: 9500);

        Http::fake([
            '*/FacturacionCodigos' => Http::sequence()
                ->push($this->cuisResponse('CUIS-09', '2027-12-31T23:59:59'), 200, ['Content-Type' => 'text/xml'])
                ->push($this->cufdResponse('CUFD-09', 'C39E23EF34124CD', '2027-01-01T23:59:59', 'Av. 6 de Agosto'), 200, ['Content-Type' => 'text/xml']),
            '*/ServicioFacturacionCompraVenta' => Http::sequence()
                ->push($this->recepcionResponse(904, 'OBSERVADA', 'REC-OBS-1'), 200, ['Content-Type' => 'text/xml'])
                ->push($this->recepcionResponse(908, 'VALIDADA', 'REC-OBS-1'), 200, ['Content-Type' => 'text/xml']),
        ]);

        $service = $this->app->make(SiatInvoiceService::class);
        $invoice = $service->emit(new SiatEmitRequest(
            charge: $charge,
            buyer: new SiatBuyer(name: 'Rosa Condori', documentNumber: '9988776'),
        ));

        self::assertSame(SiatInvoiceStatus::Observed, $invoice->status);

        $updated = $service->consult($invoice);

        self::assertSame(SiatInvoiceStatus::Accepted, $updated->status);
        self::assertSame(908, $updated->codigo_estado);
        self::assertNull($updated->error_message);
        self::assertTrue($charge->fresh()->isPaid());
        Event::assertDispatched(SiatInvoiceStatusUpdated::class, 1);
    }

    #[Test]
    public function no_reenvia_una_factura_pendiente_de_confirmacion(): void
    {
        $this->saveCredentialsForSite(1);
        $charge = $this->createPaidCharge(1, 9500);
        Http::fake([
            '*/FacturacionCodigos' => Http::sequence()
                ->push($this->cuisResponse('CUIS-10', '2027-12-31T23:59:59'))
                ->push($this->cufdResponse('CUFD-10', 'A19E23EF34124CD', '2027-01-01T23:59:59', 'Av. Demo')),
            '*/ServicioFacturacionCompraVenta' => Http::response($this->recepcionResponse(901, 'PENDIENTE', 'REC-10')),
        ]);
        $service = $this->app->make(SiatInvoiceService::class);
        $request = new SiatEmitRequest($charge, new SiatBuyer(name: 'Cliente demo', documentNumber: '1234567'));
        $invoice = $service->emit($request);
        self::assertSame(SiatInvoiceStatus::Pending, $invoice->status);
        self::assertTrue($service->emit($request)->is($invoice));
        Http::assertSentCount(3);
    }

    #[Test]
    public function respuesta_ilegible_no_duplica_factura_y_permite_conciliar_el_cuf_original(): void
    {
        Event::fake([SiatInvoiceEmitted::class, SiatInvoiceStatusUpdated::class]);
        [$service, $request] = $this->prepareSale();
        Http::fake(['*/ServicioFacturacionCompraVenta' => Http::sequence()
            ->push('<respuesta truncada')
            ->push($this->recepcionResponse(908, 'VALIDADA', 'REC-ORIGINAL'))]);

        try {
            $service->emit($request);
            self::fail('Se esperaba una recepción sin confirmar.');
        } catch (SiatException) {
            $invoice = SiatInvoice::query()->sole();
        }

        self::assertSame($invoice->cuf, $service->emit($request)->cuf);
        self::assertSame(1, SiatInvoice::query()->count());
        self::assertSame(SiatInvoiceStatus::Pending, $invoice->status);
        Event::assertNotDispatched(SiatInvoiceEmitted::class);
        Http::assertSentCount(3);

        config(['cobros-siat.default_environment' => 'otro']);
        $updated = $service->consult($invoice);
        self::assertTrue($updated->isAccepted());
        self::assertSame('REC-ORIGINAL', $updated->codigo_recepcion);
        self::assertSame($invoice->cuf, $updated->cuf);
        self::assertSame($invoice->invoice_number, $updated->invoice_number);
        self::assertSame($invoice->xml_sha256, $updated->xml_sha256);
        self::assertTrue($request->charge->fresh()->isPaid());
        Http::assertSent(fn ($r) => str_contains($r->body(), '<siat:verificacionEstadoFactura>')
            && str_contains($r->body(), '<cuf>'.$invoice->cuf.'</cuf>'));
        Http::assertSentCount(4);
        Event::assertDispatched(SiatInvoiceStatusUpdated::class, 1);
    }

    #[Test]
    public function no_reenvia_una_factura_fallida_heredada_sin_metadatos(): void
    {
        [$service, $request] = $this->prepareSale();
        Http::fake(['*/ServicioFacturacionCompraVenta' => Http::response($this->recepcionResponse(901, 'PENDIENTE', 'REC-1'))]);
        $invoice = $service->emit($request);
        $invoice->update(['metadata' => null, 'status' => SiatInvoiceStatus::Failed, 'codigo_estado' => null]);
        self::assertTrue($invoice->is($service->emit($request)));
        Http::assertSentCount(3);
    }

    #[Test]
    public function respuesta_tardia_no_revierte_una_validacion_simultanea(): void
    {
        [$service, $request] = $this->prepareSale();
        Http::fake(['*/ServicioFacturacionCompraVenta' => function () {
            $invoice = SiatInvoice::query()->sole();
            $invoice->update(['status' => SiatInvoiceStatus::Accepted, 'codigo_estado' => 908, 'codigo_recepcion' => 'REC-VALIDADA']);

            return Http::response($this->recepcionResponse(904, 'OBSERVADA', 'REC-TARDIA'));
        }]);

        $invoice = $service->emit($request);
        self::assertTrue($invoice->isAccepted());
        self::assertSame('REC-VALIDADA', $invoice->codigo_recepcion);
        self::assertTrue($service->emit($request)->is($invoice));
        Http::assertSentCount(3);
    }

    /** @return iterable<string, array{?string}> */
    public static function uncertainReplies(): iterable
    {
        yield 'conexión interrumpida' => [null];
        yield 'fallo SOAP' => ['<Envelope><Fault><faultstring>PRIVADO-QA</faultstring></Fault></Envelope>'];
        yield 'sin indicador' => ['<RespuestaServicioFacturacion><codigoEstado>908</codigoEstado></RespuestaServicioFacturacion>'];
        yield 'validación contradictoria' => ['<RespuestaServicioFacturacion><codigoEstado>908</codigoEstado><transaccion>false</transaccion></RespuestaServicioFacturacion>'];
        yield 'código parcial' => ['<RespuestaServicioFacturacion><codigoEstado>908.9</codigoEstado><transaccion>true</transaccion></RespuestaServicioFacturacion>'];
        yield 'dos estados' => ['<RespuestaServicioFacturacion><codigoEstado>908</codigoEstado><codigoEstado>905</codigoEstado><transaccion>true</transaccion></RespuestaServicioFacturacion>'];
    }

    #[Test]
    #[DataProvider('uncertainReplies')]
    public function un_resultado_ambiguo_nunca_confirma_ni_reenvia_incluso_en_cola(?string $response): void
    {
        Event::fake([SiatInvoiceEmitted::class]);
        [$service, $request] = $this->prepareSale();
        $sequence = Http::sequence();
        if ($response === null) {
            $sequence->pushFailedConnection('PRIVADO-QA');
        } else {
            $sequence->push($response);
        }
        Http::fake(['*/ServicioFacturacionCompraVenta' => $sequence]);
        $job = new EmitSiatInvoiceJob($request->charge->getKey(), $request->buyer);
        try {
            $job->handle($service);
            self::fail('Se esperaba una recepción sin confirmar.');
        } catch (SiatException $exception) {
            self::assertTrue($exception->context()['confirmation_required'] ?? false);
            self::assertStringNotContainsString('PRIVADO-QA', $exception->getMessage());
        }
        $job->handle($service);
        $invoice = SiatInvoice::query()->sole();
        self::assertTrue($invoice->needsConfirmation());
        self::assertStringNotContainsString('PRIVADO-QA', (string) $invoice->error_message);
        self::assertTrue($request->charge->fresh()->isPaid());
        Event::assertNotDispatched(SiatInvoiceEmitted::class);
    }

    #[Test]
    public function consultar_en_otro_ambiente_o_con_respuesta_invalida_no_cambia_la_factura(): void
    {
        [$service, $request] = $this->prepareSale();
        Http::fake(['*/ServicioFacturacionCompraVenta' => Http::sequence()
            ->push($this->recepcionResponse(901, 'PENDIENTE', 'REC-1'))
            ->push('<Envelope><Fault><faultstring>PRIVADO-QA</faultstring></Fault></Envelope>')]);
        $invoice = $service->emit($request);
        foreach (['otro', 'pilot'] as $environment) {
            try {
                $service->consult($invoice, $environment);
                self::fail('La consulta no debe alterar la factura.');
            } catch (SiatException $exception) {
                self::assertStringNotContainsString('PRIVADO-QA', $exception->getMessage());
            }
        }
        Http::assertSentCount(4);
        self::assertSame($invoice->getAttributes(), $invoice->fresh()->getAttributes());
    }

    /** @return array{SiatInvoiceService, SiatEmitRequest} */
    private function prepareSale(): array
    {
        $this->saveCredentialsForSite(1);
        $charge = $this->createPaidCharge(1, 9500);
        Http::fake(['*/FacturacionCodigos' => Http::sequence()
            ->push($this->cuisResponse('CUIS-10', '2027-12-31T23:59:59'))
            ->push($this->cufdResponse('CUFD-10', 'A19E23EF34124CD', '2027-01-01T23:59:59', 'Av. Demo'))]);

        return [$this->app->make(SiatInvoiceService::class), new SiatEmitRequest($charge, new SiatBuyer(name: 'Cliente demo', documentNumber: '1234567'))];
    }

    private function saveCredentialsForSite(int $siteId, SiatSector $sector = SiatSector::CompraVenta): void
    {
        $this->app->make(SiatCredentialRepository::class)->save(
            tenantId: $siteId,
            credentials: new SiatCredentials(
                baseUrl: 'https://pilotosiatservicios.impuestos.gob.bo/v2',
                token: 'token-secreto-piloto',
                nit: 1020304050,
                codigoSistema: 'SYS-SIGCM',
                modalidad: SiatCredentials::MODALIDAD_COMPUTARIZADA,
                ambiente: SiatCredentials::AMBIENTE_PILOTO,
                sucursal: 0,
                puntoVenta: 0,
                razonSocial: 'CLINICA SIGCM SRL',
                municipio: 'LA PAZ',
                actividadEconomica: '862000',
                codigoProductoSin: '86210',
                codigoProducto: 'CONSULTA',
                unidadMedida: 58,
                leyenda: 'Ley N° 453: Tienes derecho a recibir información.',
                sector: $sector,
            ),
            environment: 'pilot',
        );
    }

    private function createPaidCharge(int $siteId, int $amountCents): Charge
    {
        /** @var Charge $charge */
        $charge = Charge::query()->create([
            'site_id' => $siteId,
            'status' => ChargeState::Open,
            'currency' => 'BOB',
            'amount_cents' => $amountCents,
            'paid_amount_cents' => 0,
            'concept' => 'Consulta médica',
        ]);

        $charge->recordPayment(new Money($amountCents, 'BOB'), PaymentMethod::Cash);

        return $charge->fresh() ?? $charge;
    }

    private function cuisResponse(string $codigo, string $vigencia): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<soap:Body><ns2:cuisResponse xmlns:ns2="https://siat.impuestos.gob.bo/">'
            .'<RespuestaCuis><codigo>'.$codigo.'</codigo><fechaVigencia>'.$vigencia.'</fechaVigencia><transaccion>true</transaccion></RespuestaCuis>'
            .'</ns2:cuisResponse></soap:Body></soap:Envelope>';
    }

    private function cufdResponse(string $codigo, string $control, string $vigencia, string $direccion): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<soap:Body><ns2:cufdResponse xmlns:ns2="https://siat.impuestos.gob.bo/">'
            .'<RespuestaCufd><codigo>'.$codigo.'</codigo><codigoControl>'.$control.'</codigoControl>'
            .'<direccion>'.$direccion.'</direccion><fechaVigencia>'.$vigencia.'</fechaVigencia><transaccion>true</transaccion></RespuestaCufd>'
            .'</ns2:cufdResponse></soap:Body></soap:Envelope>';
    }

    private function recepcionResponse(int $codigoEstado, string $descripcion, string $codigoRecepcion): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<soap:Body><ns2:recepcionFacturaResponse xmlns:ns2="https://siat.impuestos.gob.bo/">'
            .'<RespuestaServicioFacturacion><codigoDescripcion>'.$descripcion.'</codigoDescripcion>'
            .'<codigoEstado>'.$codigoEstado.'</codigoEstado><codigoRecepcion>'.$codigoRecepcion.'</codigoRecepcion>'
            .'<transaccion>true</transaccion></RespuestaServicioFacturacion>'
            .'</ns2:recepcionFacturaResponse></soap:Body></soap:Envelope>';
    }

    #[Test]
    public function el_detalle_debe_cuadrar_con_el_cobro_antes_de_solicitar_codigos(): void
    {
        $this->saveCredentialsForSite(1);
        $charge = $this->createPaidCharge(siteId: 1, amountCents: 9900);
        try {
            $this->app->make(SiatInvoiceService::class)->emit(new SiatEmitRequest(
                charge: $charge,
                buyer: new SiatBuyer(name: 'Comprador demo', documentNumber: '1122334'),
                items: [new SiatInvoiceItem(description: 'Servicio', unitPriceCents: 5000, quantity: 2)],
            ));
            self::fail('Se aceptó un total distinto del cobro.');
        } catch (SiatException $e) {
            self::assertSame(__('cobros-siat::messages.errors.total_mismatch'), $e->getMessage());
        }
        Http::assertNothingSent();
        self::assertSame(0, SiatInvoice::query()->count());
    }

    #[Test]
    public function piloto_sector_17_concilia_sin_reemitir_y_conserva_el_archivo_enviado(): void
    {
        $this->saveCredentialsForSite(1, SiatSector::HospitalesClinicas);
        $charge = $this->createPaidCharge(1, 10000);
        $request = new SiatEmitRequest(
            charge: $charge,
            buyer: new SiatBuyer(name: 'CLIENTE FICTICIO', documentNumber: '1111111'),
            items: [new SiatInvoiceItem(
                description: 'Prueba sin valor fiscal', unitPriceCents: 10000,
                nroQuirofanoSalaOperaciones: 1, nombreApellidoMedico: 'PROFESIONAL FICTICIO',
                nitDocumentoMedico: '2222222',
            )],
            environment: 'pilot',
        );
        $base = 'https://pilotosiatservicios.impuestos.gob.bo/v2/';
        Http::fake([
            $base.'FacturacionCodigos' => Http::sequence()
                ->push($this->cuisResponse('CUIS-QA', '2027-12-31T23:59:59'))
                ->push($this->cufdResponse('CUFD-QA', 'A19E23EF34124CD', '2027-01-01T23:59:59', 'DOMICILIO QA')),
            $base.'ServicioFacturacionComputarizada' => Http::sequence()
                ->push('', 504)
                ->push(str_replace('recepcionFacturaResponse', 'verificacionEstadoFacturaResponse',
                    $this->recepcionResponse(908, 'VALIDADA', 'REC-QA'))),
        ]);

        $service = $this->app->make(SiatInvoiceService::class);
        try {
            $service->emit($request);
            self::fail('La recepción sin respuesta debe quedar pendiente.');
        } catch (SiatException) {
            $invoice = SiatInvoice::query()->sole();
        }

        self::assertSame(SiatInvoiceStatus::Failed, $invoice->status);
        self::assertTrue($invoice->needsConfirmation());
        self::assertTrue($service->emit($request)->is($invoice));
        Http::assertSentCount(3);
        $confirmed = $service->consult($invoice);
        self::assertTrue($confirmed->isAccepted());
        self::assertSame('REC-QA', $confirmed->codigo_recepcion);
        self::assertSame($invoice->cuf, $confirmed->cuf);
        self::assertSame(1, SiatInvoice::query()->count());
        self::assertTrue($charge->refresh()->isPaid());
        Http::assertSentCount(4);

        $operations = ['cuis', 'cufd', 'recepcionFactura', 'verificacionEstadoFactura'];
        foreach (Http::recorded() as $index => [$sent]) {
            $envelope = new \DOMDocument;
            self::assertTrue($envelope->loadXML($sent->body(), LIBXML_NONET));
            $body = $envelope->getElementsByTagNameNS('http://schemas.xmlsoap.org/soap/envelope/', 'Body')->item(0);
            self::assertInstanceOf(\DOMElement::class, $body);
            self::assertSame(1, $body->childElementCount);
            $operation = $body->firstElementChild;
            self::assertInstanceOf(\DOMElement::class, $operation);
            self::assertSame($operations[$index], $operation->localName);
            self::assertSame('https://siat.impuestos.gob.bo/', $operation->namespaceURI);
            self::assertSame('2', $operation->getElementsByTagName('codigoAmbiente')->item(0)?->textContent);
            self::assertSame('2', $operation->getElementsByTagName('codigoModalidad')->item(0)?->textContent);
            if ($index >= 2) {
                self::assertSame('17', $operation->getElementsByTagName('codigoDocumentoSector')->item(0)?->textContent);
                self::assertSame('CUIS-QA', $operation->getElementsByTagName('cuis')->item(0)?->textContent);
                self::assertSame('CUFD-QA', $operation->getElementsByTagName('cufd')->item(0)?->textContent);
            }
            if ($index === 2) {
                $gzip = base64_decode((string) $operation->getElementsByTagName('archivo')->item(0)?->textContent, true);
                self::assertIsString($gzip);
                self::assertSame(hash('sha256', $gzip), $operation->getElementsByTagName('hashArchivo')->item(0)?->textContent);
                $xml = gzdecode($gzip);
                self::assertIsString($xml);
                self::assertSame(Storage::disk('local')->get($invoice->xml_path), $xml);
                self::assertSame($confirmed->xml_sha256, hash('sha256', $xml));
                self::assertStringContainsString('<cuf>'.$confirmed->cuf.'</cuf>', $xml);
            }
            if ($index === 3) {
                self::assertSame($confirmed->cuf, $operation->getElementsByTagName('cuf')->item(0)?->textContent);
            }
            $directory = getenv('SIAT_PILOT_CONTRACT_DIR');
            if (is_string($directory) && $directory !== '') {
                PilotContract::validate($directory, $operation);
            }
        }
    }
}
