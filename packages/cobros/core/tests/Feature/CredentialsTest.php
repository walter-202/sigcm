<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\CredentialAudit;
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
        Credential::query()->create([
            'site_id' => 1,
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'uno'],
        ]);

        $threw = false;

        // El choque de unicidad aborta la transacción de RefreshDatabase, así
        // que se aísla en su propio savepoint.
        try {
            DB::transaction(fn () => Credential::query()->create([
                'site_id' => 1,
                'driver' => 'fake',
                'environment' => 'production',
                'payload' => ['username' => 'dos'],
            ]));
        } catch (QueryException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'Se esperaba una violación de unicidad.');
        $this->assertSame(1, Credential::query()->where('site_id', 1)->where('driver', 'fake')->count());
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

    public function test_rota_credenciales_dejando_auditoria(): void
    {
        $credential = Credential::query()->create([
            'site_id' => 2,
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => ['username' => 'viejo', 'password' => 'vieja-clave'],
            'public_config' => ['base_url' => 'https://x.test', 'account_masked' => '••••1111'],
        ]);

        $previous = $credential->computeFingerprint();

        $credential->forceFill([
            'payload' => ['username' => 'nuevo', 'password' => 'nueva-clave'],
            'public_config' => ['base_url' => 'https://x.test', 'account_masked' => '••••2222'],
            'rotated_at' => now(),
        ])->save();

        CredentialAudit::query()->create([
            'credential_id' => $credential->id,
            'driver' => 'fake',
            'action' => CredentialAudit::ACTION_ROTATED,
            'actor_id' => 7,
            'ip' => '127.0.0.1',
            'previous_fingerprint' => $previous,
            'new_fingerprint' => $credential->refresh()->computeFingerprint(),
        ]);

        $audit = CredentialAudit::query()->where('credential_id', $credential->id)->firstOrFail();

        $this->assertSame(CredentialAudit::ACTION_ROTATED, $audit->action);
        $this->assertNotSame($audit->previous_fingerprint, $audit->new_fingerprint);
        $this->assertStringNotContainsString('clave', (string) json_encode($audit->toArray()));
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
