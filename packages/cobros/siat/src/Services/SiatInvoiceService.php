<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Siat\Data\SiatCredentials;
use Walter\Cobros\Siat\Data\SiatEmitRequest;
use Walter\Cobros\Siat\Data\SiatInvoiceItem;
use Walter\Cobros\Siat\Data\SiatReceiptResult;
use Walter\Cobros\Siat\Enums\SiatInvoiceStatus;
use Walter\Cobros\Siat\Enums\SiatSector;
use Walter\Cobros\Siat\Events\SiatInvoiceEmitted;
use Walter\Cobros\Siat\Events\SiatInvoiceFailed;
use Walter\Cobros\Siat\Events\SiatInvoiceStatusUpdated;
use Walter\Cobros\Siat\Exceptions\SiatException;
use Walter\Cobros\Siat\Http\SiatClient;
use Walter\Cobros\Siat\Models\SiatInvoice;
use Walter\Cobros\Siat\Support\SiatCredentialRepository;
use Walter\Cobros\Siat\Support\SiatCuf;
use Walter\Cobros\Siat\Support\SiatInvoiceXml;

/**
 * Orquesta emisión y verificación de facturas SIAT sin alterar jamás el estado del cobro.
 *
 * A diferencia de guardar el intento fallido dentro de una transacción que se revierte,
 * este servicio reserva el correlativo en una transacción corta, ejecuta el SOAP fuera
 * del lock de base de datos y persiste siempre el resultado (validada, observada o fallida).
 */
final class SiatInvoiceService
{
    public function __construct(
        private readonly SiatCredentialRepository $credentialsRepository,
    ) {}

    public function emit(SiatEmitRequest $request): SiatInvoice
    {
        $charge = $this->reloadCharge($request->charge);
        $this->assertChargeBillable($charge);

        $existing = $this->existingInvoice($charge);
        if ($existing !== null) {
            return $existing;
        }

        $items = $request->items !== []
            ? $request->items
            : [
                new SiatInvoiceItem(
                    description: trim((string) $charge->concept) !== ''
                        ? (string) $charge->concept
                        : (string) __('cobros-siat::messages.generic_service'),
                    unitPriceCents: $charge->amount->cents,
                ),
            ];

        $total = array_sum(array_map(static fn (SiatInvoiceItem $item): int => $item->subTotalCents(), $items));
        if ($total !== $charge->amount->cents) {
            throw new SiatException((string) __('cobros-siat::messages.errors.total_mismatch'));
        }

        $tenantColumn = Charge::cobrosTenantColumn();
        $tenantId = $charge->getAttribute($tenantColumn);
        $tenantId = $tenantId === null ? null : (int) $tenantId;

        $credentials = $this->credentialsRepository->forTenant($tenantId, $request->environment);

        if (! $credentials->isComplete()) {
            throw new SiatException((string) __('cobros-siat::messages.errors.incomplete_credentials'));
        }

        if (! $credentials->isComputarizada()) {
            throw new SiatException((string) __('cobros-siat::messages.errors.unsupported_modality'));
        }

        [$buyerDoc, $buyerComplement] = $request->buyer->resolvedDocument();

        if ($buyerDoc === '') {
            throw new SiatException((string) __('cobros-siat::messages.errors.missing_buyer_document'));
        }

        $sector = $request->sector ?? $credentials->sector;
        $paymentMethod = $request->paymentMethod ?? $this->resolvePaymentMethod($charge);
        if ($sector === SiatSector::HospitalesClinicas) {
            SiatInvoiceXml::assertHospitalDetails($items, $paymentMethod);
        }

        $timezone = (string) config('cobros-siat.timezone', 'America/La_Paz');
        $issuedAt = $request->issuedAt !== null
            ? CarbonImmutable::instance($request->issuedAt)->setTimezone($timezone)
            : CarbonImmutable::now($timezone);

        $client = new SiatClient($credentials);
        $credentials = $this->ensureFreshCodes($tenantId, $credentials, $client, $request->environment, $request->emittedByUserId);
        $cuis = $credentials->freshCuis($issuedAt);
        $cufd = $credentials->freshCufd($issuedAt);

        if ($cuis === null || $cufd === null) {
            throw new SiatException((string) __('cobros-siat::messages.errors.codes_unavailable'));
        }

        $issuerAddress = trim($request->issuerAddress) !== ''
            ? trim($request->issuerAddress)
            : ($cufd['direccion'] ?? $credentials->municipio);

        /** @var array{invoice: SiatInvoice, xml: string} $prepared */
        $prepared = DB::transaction(function () use (
            $charge,
            $tenantColumn,
            $tenantId,
            $credentials,
            $sector,
            $request,
            $buyerDoc,
            $buyerComplement,
            $cufd,
            $issuedAt,
            $items,
            $paymentMethod,
            $issuerAddress,
        ): array {
            // Serializa los intentos del mismo cobro, incluso sin factura previa.
            $locked = $charge->newQueryWithoutScopes()->lockForUpdate()->findOrFail($charge->getKey());
            $this->assertChargeBillable($locked);
            if ($locked->amount->cents !== $charge->amount->cents || $locked->getAttribute($tenantColumn) !== $charge->getAttribute($tenantColumn)) {
                throw new SiatException((string) __('cobros-siat::messages.errors.charge_changed'));
            }

            $existing = $this->existingInvoice($locked);
            if ($existing instanceof SiatInvoice) {
                return ['invoice' => $existing, 'xml' => ''];
            }

            $number = $this->nextInvoiceNumber($tenantColumn, $tenantId);
            $cuf = SiatCuf::make(
                nit: $credentials->nit,
                issuedAt: $issuedAt,
                sucursal: $credentials->sucursal,
                modalidad: $credentials->modalidad,
                tipoEmision: SiatCredentials::EMISION_ONLINE,
                tipoFactura: SiatCredentials::TIPO_FACTURA_CREDITO_FISCAL,
                tipoDocumentoSector: $sector->value,
                numeroFactura: $number,
                puntoVenta: $credentials->puntoVenta,
                codigoControl: $cufd['control'],
            );

            $xml = SiatInvoiceXml::build(
                credentials: $credentials,
                sector: $sector,
                buyer: $request->buyer,
                items: $items,
                invoiceNumber: $number,
                cuf: $cuf,
                cufd: $cufd['codigo'],
                issuedAt: $issuedAt,
                issuerAddress: $issuerAddress,
                issuerPhone: $request->issuerPhone,
                paymentMethod: $paymentMethod,
                usuario: $request->issuedBy,
                hospitalMetadata: $request->hospitalMetadata,
            );

            $disk = (string) config('cobros-siat.storage.disk', 'local');
            $prefix = trim((string) config('cobros-siat.storage.prefix', 'siat-invoices'), '/');
            $tenantSegment = $tenantId === null ? 'global' : 'site-'.$tenantId;
            $path = sprintf('%s/%s/charge-%d-%s.xml', $prefix, $tenantSegment, (int) $charge->getKey(), $cuf);

            if (! Storage::disk($disk)->put($path, $xml)) {
                throw new SiatException((string) __('cobros-siat::messages.errors.xml_storage_failed'));
            }

            /** @var SiatInvoice $invoice */
            $invoice = SiatInvoice::query()->create([
                $tenantColumn => $tenantId,
                'charge_id' => $charge->getKey(),
                'sector_code' => $sector,
                'invoice_number' => $number,
                'cuf' => $cuf,
                'cufd' => $cufd['codigo'],
                'status' => SiatInvoiceStatus::Pending,
                'issued_at' => $issuedAt,
                'amount_cents' => $charge->amount->cents,
                'currency' => $charge->amount->currency,
                'buyer_document' => $buyerDoc,
                'buyer_complement' => $buyerComplement,
                'buyer_name' => mb_substr(trim($request->buyer->name), 0, 160),
                'xml_sha256' => hash('sha256', $xml),
                'xml_disk' => $disk,
                'xml_path' => $path,
                'emitted_by' => $request->emittedByUserId,
                'metadata' => ['environment' => $this->credentialsRepository->resolveEnvironment($request->environment)],
            ]);

            return ['invoice' => $invoice, 'xml' => $xml];
        });

        $invoice = $prepared['invoice'];

        if ($prepared['xml'] === '') {
            return $invoice;
        }

        try {
            $result = $client->recepcionFactura($cuis, $cufd['codigo'], $prepared['xml'], $issuedAt, $sector);
        } catch (SiatException $exception) {
            // Un fallo de transporte no prueba que el SIN haya descartado la factura.
            $httpStatus = $exception->context()['http_status'] ?? null;
            $detail = ($httpStatus === null ? '' : $exception->getMessage().' ')
                .__('cobros-siat::messages.errors.unconfirmed');
            $result = new SiatReceiptResult(
                $httpStatus === null ? SiatInvoiceStatus::Pending : SiatInvoiceStatus::Failed,
                null, null, $detail,
            );
            $saved = $this->recordResult($invoice, $result);
            if ($saved->status->isFinal()) {
                return $saved;
            }
            if ($saved->status === SiatInvoiceStatus::Failed) {
                SiatInvoiceFailed::dispatch($saved, $detail);
            }

            throw new SiatException($detail, ['confirmation_required' => true]);
        }

        $invoice = $this->recordResult($invoice, $result);
        if ($invoice->isAccepted()) {
            SiatInvoiceEmitted::dispatch($invoice);
        } elseif ($invoice->status === SiatInvoiceStatus::Failed) {
            SiatInvoiceFailed::dispatch($invoice, $invoice->status->label());
        }

        return $invoice;
    }

    public function consult(SiatInvoice $invoice, ?string $environment = null): SiatInvoice
    {
        $tenantColumn = Charge::cobrosTenantColumn();
        $invoice = $invoice->fresh() ?? throw new SiatException((string) __('cobros-siat::messages.errors.invoice_missing'));
        $original = $invoice->metadata['environment'] ?? null;
        if (is_string($original)) {
            if ($environment !== null && $this->credentialsRepository->resolveEnvironment($environment) !== $original) {
                throw new SiatException((string) __('cobros-siat::messages.errors.environment_mismatch'));
            }
            $environment = $original;
        }
        $tenantId = $invoice->getAttribute($tenantColumn);
        $tenantId = $tenantId === null ? null : (int) $tenantId;

        $credentials = $this->credentialsRepository->forTenant($tenantId, $environment);

        if (! $credentials->isComplete()) {
            throw new SiatException((string) __('cobros-siat::messages.errors.incomplete_credentials'));
        }

        $client = new SiatClient($credentials);
        $credentials = $this->ensureFreshCodes($tenantId, $credentials, $client, $environment, null);
        $cuis = $credentials->freshCuis();
        $cufd = $credentials->freshCufd();

        if ($cuis === null || $cufd === null) {
            throw new SiatException((string) __('cobros-siat::messages.errors.codes_unavailable'));
        }

        $result = $client->verificacionEstadoFactura(
            cuis: $cuis,
            cufd: $cufd['codigo'],
            cuf: (string) $invoice->cuf,
            sector: $invoice->sector_code,
        );

        $invoice = $this->recordResult($invoice, $result);
        SiatInvoiceStatusUpdated::dispatch($invoice);

        return $invoice;
    }

    private function recordResult(SiatInvoice $invoice, SiatReceiptResult $result): SiatInvoice
    {
        // El SOAP no mantiene bloqueos. Una respuesta tardía no puede degradar
        // la confirmación obtenida por otro proceso con el mismo CUF.
        return DB::transaction(static function () use ($invoice, $result): SiatInvoice {
            $current = SiatInvoice::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($invoice->getKey());
            if ($current->status === SiatInvoiceStatus::Annulled
                || ($current->isAccepted() && (! $invoice->isAccepted() || $result->status !== SiatInvoiceStatus::Annulled))
                || (! $result->status->isFinal() && $current->status !== $invoice->status)) {
                return $current;
            }

            $current->forceFill([
                'status' => $result->status,
                'codigo_estado' => $result->codigoEstado,
                'codigo_recepcion' => $result->codigoRecepcion ?? $current->codigo_recepcion,
                'error_message' => $result->status === SiatInvoiceStatus::Accepted ? null : $result->mensaje,
            ])->save();

            return $current->refresh();
        });
    }

    private function existingInvoice(Charge $charge): ?SiatInvoice
    {
        return SiatInvoice::query()
            ->withoutGlobalScopes()
            ->where('charge_id', $charge->getKey())
            // Incluye fallos históricos con CUF. Consultar el original antes
            // de volver a emitir, también si se observa o se pierde la respuesta.
            ->where('status', '!=', SiatInvoiceStatus::Annulled->value)
            ->latest('id')
            ->first();
    }

    private function reloadCharge(Charge $charge): Charge
    {
        /** @var class-string<Charge> $chargeModel */
        $chargeModel = CobrosServiceProvider::chargeModel();

        /** @var Charge $fresh */
        $fresh = $chargeModel::query()
            ->withoutGlobalScopes()
            ->with('payments')
            ->whereKey($charge->getKey())
            ->firstOrFail();

        return $fresh;
    }

    private function assertChargeBillable(Charge $charge): void
    {
        if ($charge->isVoided()) {
            throw new SiatException((string) __('cobros-siat::messages.errors.charge_voided'));
        }

        if (! $charge->isPaid() || $charge->balance()->cents > 0) {
            throw new SiatException((string) __('cobros-siat::messages.errors.charge_not_paid'));
        }

        if (strtoupper($charge->amount->currency) !== 'BOB') {
            throw new SiatException((string) __('cobros-siat::messages.errors.unsupported_currency', [
                'currency' => $charge->amount->currency,
            ]));
        }
    }

    private function resolvePaymentMethod(Charge $charge): PaymentMethod
    {
        $completed = $charge->payments->first(
            static fn (Payment $payment): bool => $payment->status === PaymentStatus::Completed,
        );

        if (! $completed instanceof Payment) {
            return PaymentMethod::Cash;
        }

        return $completed->method;
    }

    private function ensureFreshCodes(
        ?int $tenantId,
        SiatCredentials $credentials,
        SiatClient $client,
        ?string $environment,
        ?int $actorId,
    ): SiatCredentials {
        $codes = [];

        if ($credentials->freshCuis() === null) {
            $cuis = $client->cuis();
            $codes['cuis'] = $cuis['codigo'];
            $codes['cuis_expires_at'] = $cuis['fechaVigencia']->toIso8601String();
            $credentials = $credentials->withCodes($codes);
        }

        if ($credentials->freshCufd() === null) {
            $cuisCode = $credentials->freshCuis();

            if ($cuisCode === null) {
                throw new SiatException((string) __('cobros-siat::messages.errors.codes_unavailable'));
            }

            $cufd = $client->cufd($cuisCode);
            $codes['cufd'] = $cufd['codigo'];
            $codes['cufd_control'] = $cufd['codigoControl'];
            $codes['cufd_expires_at'] = $cufd['fechaVigencia']->toIso8601String();
            $codes['cufd_address'] = $cufd['direccion'];
            $credentials = $credentials->withCodes($codes);
        }

        if ($codes !== []) {
            $this->credentialsRepository->save($tenantId, $credentials, $environment, $actorId);
        }

        return $credentials;
    }

    private function nextInvoiceNumber(string $tenantColumn, ?int $tenantId): int
    {
        $query = SiatInvoice::query()->withoutGlobalScopes();

        if ($tenantId === null) {
            $query->whereNull($tenantColumn);
        } else {
            $query->where($tenantColumn, $tenantId);
        }

        // PostgreSQL no admite FOR UPDATE sobre MAX. El bloqueo por sede
        // dura hasta el commit y cubre también el primer número de la serie.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', [
                'cobros_siat_invoices', (string) ($tenantId ?? 'global'),
            ]);
        }

        $max = (int) $query->max('invoice_number');

        return $max + 1;
    }
}
