<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\CredentialAudit;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Support\Redactor;
use Walter\Cobros\Tests\TestCase;

final class CredentialsTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_tablas_del_paquete_existen(): void
    {
        foreach ([
            'cobros_charges',
            'cobros_payments',
            'cobros_attempts',
            'cobros_webhook_calls',
            'cobros_credentials',
            'cobros_credential_audits',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Falta la tabla {$table}.");
        }
    }

    public function test_el_payload_se_guarda_cifrado_en_la_base(): void
    {
        $credential = Credential::query()->create([
            'driver' => 'fake',
            'environment' => 'sandbox',
            'payload' => ['username' => 'demo', 'password' => 'super-secreta-123'],
            'public_config' => ['base_url' => 'https://sandbox.example.test', 'account_masked' => '••••4821'],
        ]);

        $raw = DB::table('cobros_credentials')->where('id', $credential->id)->value('payload');

        $this->assertIsString($raw);
        $this->assertStringNotContainsString('super-secreta-123', $raw);
        $this->assertStringNotContainsString('demo', $raw);

        $this->assertSame('super-secreta-123', $credential->refresh()->getAttribute('payload')['password']);
    }

    public function test_el_payload_no_se_expone_al_serializar(): void
    {
        $credential = Credential::query()->create([
            'driver' => 'fake',
            'environment' => 'sandbox',
            'payload' => ['password' => 'no-debe-salir'],
        ]);

        $this->assertArrayNotHasKey('payload', $credential->toArray());
        $this->assertStringNotContainsString('no-debe-salir', (string) json_encode($credential));
    }

    public function test_unicidad_por_sede_driver_y_ambiente(): void
    {
        // `site_id` es la columna del tenant y no está en `$fillable`, así que se
        // asigna explícitamente para que la prueba cubra la unicidad real.
        $first = new Credential([
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'uno'],
        ]);
        $first->setAttribute(config('cobros.tenant.column', 'site_id'), 1);
        $first->save();

        $threw = false;

        // El choque de unicidad aborta la transacción de RefreshDatabase, así
        // que se aísla en su propio savepoint.
        try {
            DB::transaction(function (): void {
                $duplicate = new Credential([
                    'driver' => 'fake',
                    'environment' => 'production',
                    'payload' => ['username' => 'dos'],
                ]);
                $duplicate->setAttribute(config('cobros.tenant.column', 'site_id'), 1);
                $duplicate->save();
            });
        } catch (QueryException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Se esperaba una violación de unicidad.');
        $this->assertSame(1, Credential::query()->withoutGlobalScopes()->where('site_id', 1)->where('driver', 'fake')->count());
    }

    public function test_la_huella_no_depende_del_secreto(): void
    {
        $a = new Credential([
            'payload' => ['username' => 'demo', 'password' => 'uno'],
            'public_config' => ['base_url' => 'https://x.test', 'account_masked' => '••••4821'],
        ]);
        $b = new Credential([
            'payload' => ['username' => 'demo', 'password' => 'otra'],
            'public_config' => ['base_url' => 'https://x.test', 'account_masked' => '••••4821'],
        ]);

        $this->assertSame($a->computeFingerprint(), $b->computeFingerprint());
        $this->assertSame(64, strlen($a->computeFingerprint()));
    }

    public function test_rota_credenciales_dejando_auditoria_sin_inserts_manuales(): void
    {
        $credential = Credential::query()->create([
            'site_id' => 2,
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'viejo', 'password' => 'vieja-clave'],
            'public_config' => ['base_url' => 'https://x.test', 'account_masked' => '••••1111'],
        ]);

        // El alta ya deja su fila de auditoría.
        $created = CredentialAudit::query()->where('credential_id', $credential->id)->sole();
        $this->assertSame(CredentialAudit::ACTION_CREATED, $created->action);
        $this->assertNotNull($created->new_fingerprint);
        $this->assertNull($created->previous_fingerprint);

        $credential->forceFill([
            'payload' => ['username' => 'nuevo', 'password' => 'nueva-clave'],
            'public_config' => ['base_url' => 'https://x.test', 'account_masked' => '••••2222'],
            'rotated_at' => now(),
        ])->save();

        $rotated = CredentialAudit::query()
            ->where('credential_id', $credential->id)
            ->where('action', CredentialAudit::ACTION_ROTATED)
            ->sole();

        $this->assertNotSame($rotated->previous_fingerprint, $rotated->new_fingerprint);
        $this->assertSame($credential->computeFingerprint(), $rotated->new_fingerprint);
        $this->assertStringNotContainsString('clave', (string) json_encode($rotated->toArray()));
        $this->assertStringNotContainsString('vieja-clave', (string) json_encode($rotated->toArray()));
    }

    public function test_un_cambio_que_no_toca_el_payload_no_es_rotacion(): void
    {
        $credential = Credential::query()->create([
            'site_id' => 3,
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'demo', 'password' => 'x'],
        ]);

        $before = CredentialAudit::query()->where('credential_id', $credential->id)->count();

        $credential->forceFill(['is_active' => false])->save();

        $this->assertSame($before, CredentialAudit::query()->where('credential_id', $credential->id)->count());
    }

    public function test_el_borrado_deja_auditoria_cleared(): void
    {
        $credential = Credential::query()->create([
            'site_id' => 4,
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'demo', 'password' => 'x'],
        ]);

        $fingerprint = $credential->computeFingerprint();
        $credential->delete();

        $cleared = CredentialAudit::query()
            ->where('driver', 'fake')
            ->where('action', CredentialAudit::ACTION_CLEARED)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($fingerprint, $cleared->previous_fingerprint);
        $this->assertNull($cleared->new_fingerprint);
    }

    public function test_la_auditoria_registra_actor_e_ip(): void
    {
        $credential = Credential::query()->create([
            'site_id' => 5,
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'demo', 'password' => 'x'],
        ]);

        $audit = CredentialAudit::query()->where('credential_id', $credential->id)->sole();

        $this->assertSame('127.0.0.1', $audit->ip);
        $this->assertNull($audit->actor_id);
    }

    public function test_no_se_duplica_un_pago_con_comprobante_en_la_misma_sede(): void
    {
        $charge = Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => 10000,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => 1,
        ]);

        $base = [
            'charge_id' => $charge->id,
            'site_id' => 1,
            'status' => 'completed',
            'method' => 'transfer',
            'currency' => 'BOB',
            'amount_cents' => 10000,
            'reference' => 'TRF-001',
        ];

        Payment::query()->create($base + [
            'idempotency_key' => (string) Str::ulid(),
        ]);

        $threw = false;

        try {
            DB::transaction(fn () => Payment::query()->create($base + [
                'idempotency_key' => (string) Str::ulid(),
            ]));
        } catch (QueryException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Se esperaba una violación de unicidad por referencia.');
    }

    public function test_el_efectivo_no_entra_en_el_indice_de_referencias(): void
    {
        $charge = Charge::query()->create([
            'status' => ChargeState::Open,
            'amount_cents' => 5000,
            'currency' => 'BOB',
            'concept' => 'Consulta',
            'site_id' => 1,
        ]);

        foreach ([1, 2] as $ignored) {
            Payment::query()->create([
                'charge_id' => $charge->id,
                'site_id' => 1,
                'status' => 'completed',
                'method' => 'cash',
                'currency' => 'BOB',
                'amount_cents' => 5000,
                'reference' => 'CAJA-1',
                'idempotency_key' => (string) Str::ulid(),
            ]);
        }

        $this->assertSame(2, $charge->payments()->count());
    }

    public function test_el_redactor_enmascara_cuentas_y_secretos(): void
    {
        $redacted = Redactor::array([
            'username' => 'demo',
            'password' => 'x',
            'account' => '1234567890123456',
            'nested' => ['token' => 'abc', 'safe' => 'ok'],
            'cuenta_origen' => '9999',
        ]);

        $this->assertSame(Redactor::MASK, $redacted['password']);
        $this->assertSame(Redactor::MASK, $redacted['account']);
        $this->assertSame(Redactor::MASK, $redacted['nested']['token']);
        $this->assertSame(Redactor::MASK, $redacted['cuenta_origen']);
        $this->assertSame('ok', $redacted['nested']['safe']);
        $this->assertSame('••••••••••••3456', Redactor::account('1234567890123456'));
        $this->assertSame(Redactor::MASK, Redactor::account(''));
    }
}
