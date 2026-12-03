<?php

declare(strict_types=1);

namespace Walter\Cobros\Support;

use Illuminate\Http\Request;
use PHPUnit\Framework\Assert;
use Walter\Cobros\Contracts\CancelsQrCharges;
use Walter\Cobros\Contracts\CreatesQrCharges;
use Walter\Cobros\Contracts\Gateway;
use Walter\Cobros\Contracts\HandlesWebhooks;
use Walter\Cobros\Contracts\HealthCheckResult;
use Walter\Cobros\Contracts\QueriesChargeStatus;
use Walter\Cobros\Data\ChargeStatusResult;
use Walter\Cobros\Data\GatewayContext;
use Walter\Cobros\Data\QrRequest;
use Walter\Cobros\Data\QrResult;
use Walter\Cobros\Data\RemoteStatus;
use Walter\Cobros\Data\WebhookVerification;
use Walter\Cobros\Enums\ChargeStatus;
use Walter\Cobros\Enums\GatewayCapability;
use Walter\Cobros\Exceptions\AmbiguousOutcome;
use Walter\Cobros\Exceptions\Rejected;
use Walter\Cobros\Exceptions\Unreachable;
use Walter\Cobros\Money;

/**
 * Driver de mentira para pruebas y entornos locales.
 *
 * Reproduce los casos difíciles del banco (timeout al crear, respuesta
 * desconocida, anulación rechazada, pago tardío) y guarda lo que recibió para
 * poder afirmarlo desde las pruebas con `assertQrCreated()` etc.
 */
final class FakeGateway implements CancelsQrCharges, CreatesQrCharges, Gateway, HandlesWebhooks, QueriesChargeStatus
{
    /** Escenario: el cobro se paga tras N consultas. */
    public const string SCENARIO_PAY_AFTER = 'pay_after';

    /** Escenario: la creación del QR se queda sin respuesta. */
    public const string SCENARIO_TIMEOUT_ON_CREATE = 'timeout_on_create';

    /** Escenario: la consulta devuelve un estado no reconocido. */
    public const string SCENARIO_UNKNOWN = 'unknown';

    /** Escenario: el banco rechaza la anulación. */
    public const string SCENARIO_REJECT_CANCEL = 'reject_cancel';

    /** Escenario: la anulación no recibe respuesta (timeout). */
    public const string SCENARIO_TIMEOUT_CANCEL = 'timeout_cancel';

    /** Escenario: consultas pendientes y anulación rechazada. */
    public const string SCENARIO_PENDING_FAIL_CANCEL = 'pending_fail_cancel';

    /** @var list<array{request: QrRequest, context: GatewayContext}> */
    private array $created = [];

    /** @var list<array{externalId: string, context: GatewayContext}> */
    private array $cancelled = [];

    /** @var list<array{externalId: string, context: GatewayContext}> */
    private array $queries = [];

    /** @var array<string, int> */
    private array $polls = [];

    private string $scenario = 'paid_immediately';

    private int $payAfterPolls = 0;

    /**
     * Escenario activo; ver las constantes `SCENARIO_*`.
     */
    public function willPayAfter(int $polls = 0): self
    {
        $this->scenario = self::SCENARIO_PAY_AFTER;
        $this->payAfterPolls = max(0, $polls);

        return $this;
    }

    /**
     * Mantiene el pago pendiente pero hace fallar la anulación.
     */
    public function willFailCancelWhilePending(): self
    {
        $this->scenario = self::SCENARIO_PENDING_FAIL_CANCEL;

        return $this;
    }

    public function willTimeoutOnCreate(): self
    {
        $this->scenario = self::SCENARIO_TIMEOUT_ON_CREATE;

        return $this;
    }

    public function willReturnUnknown(): self
    {
        $this->scenario = self::SCENARIO_UNKNOWN;

        return $this;
    }

    public function willRejectCancel(): self
    {
        $this->scenario = self::SCENARIO_REJECT_CANCEL;

        return $this;
    }

    /**
     * Simula que la anulación se queda sin respuesta (timeout de red).
     */
    public function willTimeoutOnCancel(): self
    {
        $this->scenario = self::SCENARIO_TIMEOUT_CANCEL;

        return $this;
    }

    public function name(): string
    {
        return 'fake';
    }

    /**
     * @return list<string>
     */
    public function capabilities(): array
    {
        return [
            GatewayCapability::QrCharges->value,
            GatewayCapability::ChargeStatus->value,
            GatewayCapability::CancelQr->value,
        ];
    }

    public function healthCheck(GatewayContext $context): HealthCheckResult
    {
        return $this->scenario === self::SCENARIO_TIMEOUT_ON_CREATE
            ? HealthCheckResult::fail('El banco falso no responde (escenario de timeout).')
            : HealthCheckResult::ok('Banco falso disponible.');
    }

    /**
     * @return array<string, array{label: string, required: bool, secret: bool, hint?: string}>
     */
    public function credentialSchema(): array
    {
        return [
            'username' => ['label' => 'Usuario', 'required' => true, 'secret' => false],
            'password' => ['label' => 'Contraseña', 'required' => true, 'secret' => true],
            'base_url' => ['label' => 'URL base', 'required' => true, 'secret' => false, 'hint' => 'https://…'],
        ];
    }

    public function createQr(QrRequest $request, GatewayContext $context): QrResult
    {
        $this->created[] = ['request' => $request, 'context' => $context];

        if ($this->scenario === self::SCENARIO_TIMEOUT_ON_CREATE) {
            throw Unreachable::forDriver('fake', 'timeout simulado al crear el QR');
        }

        $externalId = 'FAKE-'.$request->idempotencyKey;

        // El banco falso no sirve imágenes por red: devuelve un texto estable
        // (`fake-qr:{referencia}`) y deja `qrImageUrl` nulo. La capa de UI genera
        // el PNG a partir de ese texto; una URL a un host muerto solo producía
        // un icono roto en el modal.
        return new QrResult(
            externalId: $externalId,
            qrPayload: 'fake-qr:'.$request->reference,
            qrImageUrl: null,
            bankExpiresAt: $request->expiresAt,
            status: new RemoteStatus('PENDING', ChargeStatus::Pending),
        );
    }

    public function queryChargeStatus(string $externalId, GatewayContext $context): ChargeStatusResult
    {
        $this->queries[] = ['externalId' => $externalId, 'context' => $context];
        $this->polls[$externalId] = ($this->polls[$externalId] ?? 0) + 1;

        if ($this->scenario === self::SCENARIO_UNKNOWN) {
            return new ChargeStatusResult(RemoteStatus::unknown('FAKE_UNMAPPED', 'Código no documentado del banco falso'));
        }

        $paid = match ($this->scenario) {
            self::SCENARIO_PAY_AFTER => $this->polls[$externalId] > $this->payAfterPolls,
            self::SCENARIO_PENDING_FAIL_CANCEL => false,
            default => true,
        };

        if (! $paid) {
            return new ChargeStatusResult(new RemoteStatus('PENDING', ChargeStatus::Pending));
        }

        return new ChargeStatusResult(
            status: new RemoteStatus('PAID', ChargeStatus::Paid),
            paidAmount: $this->createdAmount($externalId),
            paidAt: now(),
            bankReference: 'REF-'.$externalId,
            receiptNumber: 'REC-'.substr(md5($externalId), 0, 8),
        );
    }

    /**
     * El fake acepta el aviso como «sin firma»: sirve para probar que un aviso
     * nunca marca pagado por sí solo y que el job consulta el estado.
     */
    public function extractExternalId(Request $request, GatewayContext $context): ?string
    {
        $externalId = $request->input('external_id');

        return is_string($externalId) && $externalId !== '' ? $externalId : null;
    }

    public function verify(Request $request, GatewayContext $context): WebhookVerification
    {
        $externalId = $this->extractExternalId($request, $context);

        return WebhookVerification::unsignedNeedsPoll($externalId, 'Aviso sin firma del banco falso.');
    }

    public function cancelQr(string $externalId, GatewayContext $context): void
    {
        if (in_array($this->scenario, [self::SCENARIO_REJECT_CANCEL, self::SCENARIO_PENDING_FAIL_CANCEL], true)) {
            throw Rejected::withReason('El banco falso no permite anular este QR', 'FAKE_CANNOT_CANCEL');
        }

        if ($this->scenario === self::SCENARIO_TIMEOUT_CANCEL) {
            throw Unreachable::forDriver('fake', 'timeout simulado al anular el QR');
        }

        $this->cancelled[] = ['externalId' => $externalId, 'context' => $context];
    }

    /**
     * Simula que la respuesta de la creación se perdió tras enviarla.
     */
    public function ambiguousCreate(): never
    {
        throw AmbiguousOutcome::forDriver('fake', 'respuesta perdida tras enviar el QR');
    }

    // ------------------------------------------------------------------
    // Aserciones para pruebas
    // ------------------------------------------------------------------

    public function assertQrCreated(?callable $check = null): void
    {
        Assert::assertNotEmpty($this->created, 'No se creó ningún QR en el banco falso.');

        if ($check !== null) {
            Assert::assertTrue(
                (bool) $check($this->created[array_key_last($this->created)]['request']),
                'El QR creado no cumple la condición esperada.',
            );
        }
    }

    public function assertQrCreatedTimes(int $times): void
    {
        Assert::assertCount($times, $this->created, "Se esperaban {$times} creaciones de QR.");
    }

    public function assertCancelled(?string $externalId = null): void
    {
        $ids = array_column($this->cancelled, 'externalId');

        if ($externalId === null) {
            Assert::assertNotEmpty($ids, 'No se anuló ningún QR.');

            return;
        }

        Assert::assertContains($externalId, $ids, "No se anuló el QR [{$externalId}].");
    }

    public function assertNotCancelled(?string $externalId = null): void
    {
        $ids = array_column($this->cancelled, 'externalId');

        if ($externalId === null) {
            Assert::assertEmpty($ids, 'No se esperaba ninguna anulación.');

            return;
        }

        Assert::assertNotContains($externalId, $ids, "No se esperaba anular el QR [{$externalId}].");
    }

    public function assertQueried(?string $externalId = null): void
    {
        $ids = array_column($this->queries, 'externalId');

        if ($externalId === null) {
            Assert::assertNotEmpty($ids, 'No se consultó ningún estado.');

            return;
        }

        Assert::assertContains($externalId, $ids, "No se consultó el estado de [{$externalId}].");
    }

    public function assertNothingSubmitted(): void
    {
        Assert::assertEmpty($this->created, 'No se esperaba enviar nada al banco.');
    }

    /**
     * @return list<array{request: QrRequest, context: GatewayContext}>
     */
    public function createdRequests(): array
    {
        return $this->created;
    }

    private function createdAmount(string $externalId): ?Money
    {
        foreach ($this->created as $creation) {
            if ('FAKE-'.$creation['request']->idempotencyKey === $externalId) {
                return $creation['request']->amount;
            }
        }

        return null;
    }
}
