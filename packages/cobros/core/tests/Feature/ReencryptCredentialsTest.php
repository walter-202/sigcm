<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Feature;

use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Support\CredentialCipher;
use Walter\Cobros\Tests\TestCase;

final class ReencryptCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private string $keyA;

    private string $keyB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->keyA = 'base64:'.base64_encode(random_bytes(32));
        $this->keyB = 'base64:'.base64_encode(random_bytes(32));

        // La app arranca con la llave A activa.
        config(['app.key' => $this->keyA]);
    }

    /**
     * Guarda una credencial cifrada con la llave indicada, sin pasar por el
     * cast del modelo (que siempre usaría la llave activa de la app).
     */
    private function seedCredentialWith(string $key, string $secret): Credential
    {
        $payload = (new Encrypter($this->raw($key), CredentialCipher::CIPHER))
            ->encrypt(json_encode(['username' => 'demo', 'password' => $secret], JSON_THROW_ON_ERROR), false);

        $id = DB::table('cobros_credentials')->insertGetId([
            'driver' => 'fake',
            'environment' => 'production',
            'payload' => $payload,
            'public_config' => json_encode(['base_url' => 'https://banco.test', 'account_masked' => '••••1234'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Credential::query()->withoutGlobalScopes()->findOrFail($id);
    }

    private function raw(string $key): string
    {
        return base64_decode(substr($key, 7), true) ?: $key;
    }

    /**
     * Descifra el payload crudo de una credencial con la llave dada.
     *
     * @return array<string, mixed>|null
     */
    private function decryptRaw(Credential $credential, string $key): ?array
    {
        $raw = (string) DB::table('cobros_credentials')->where('id', $credential->id)->value('payload');

        try {
            $plain = (new Encrypter($this->raw($key), CredentialCipher::CIPHER))->decrypt($raw, false);

            return json_decode($plain, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
    }

    public function test_rota_de_la_llave_a_a_la_b(): void
    {
        $credential = $this->seedCredentialWith($this->keyA, 'secreto-de-la-clave-a');

        $this->assertNotNull($this->decryptRaw($credential, $this->keyA), 'Debe descifrar con A antes de rotar.');

        $this->artisan('cobros:reencrypt-credentials', [
            '--from' => $this->keyA,
            '--to' => $this->keyB,
        ])->assertSuccessful();

        $after = $this->decryptRaw($credential->refresh(), $this->keyB);

        $this->assertSame('secreto-de-la-clave-a', $after['password'] ?? null);
        $this->assertNull($this->decryptRaw($credential, $this->keyA), 'Con A ya no debe descifrar.');
    }

    public function test_sin_from_usa_las_llaves_previas_y_sin_to_la_llave_activa(): void
    {
        $credential = $this->seedCredentialWith($this->keyA, 'secreto-previo');

        config(['app.previous_keys' => $this->keyA, 'app.key' => $this->keyB]);

        $this->artisan('cobros:reencrypt-credentials')->assertSuccessful();

        $this->assertSame('secreto-previo', $this->decryptRaw($credential->refresh(), $this->keyB)['password'] ?? null);
        $this->assertNull($this->decryptRaw($credential, $this->keyA));
    }

    public function test_el_cast_sigue_leyendo_tras_la_rotacion_con_la_llave_activa(): void
    {
        $credential = $this->seedCredentialWith($this->keyA, 'secreto-cast');

        $this->artisan('cobros:reencrypt-credentials', [
            '--from' => $this->keyA,
            '--to' => $this->keyB,
        ])->assertSuccessful();

        // Ahora la app corre con B y el cast `encrypted:array` debe leer bien.
        config(['app.key' => $this->keyB]);
        Crypt::clearResolvedInstances();

        $this->assertSame('secreto-cast', $credential->refresh()->getAttribute('payload')['password'] ?? null);
    }

    public function test_falla_si_ninguna_llave_descifra(): void
    {
        $credential = $this->seedCredentialWith($this->keyA, 'secreto');

        $this->artisan('cobros:reencrypt-credentials', [
            '--from' => $this->keyB,
            '--to' => $this->keyB,
        ])->assertFailed();

        // El payload original queda intacto: no se corrompe la credencial.
        $this->assertNotNull($this->decryptRaw($credential->refresh(), $this->keyA));
    }

    public function test_no_imprime_el_secreto(): void
    {
        $this->seedCredentialWith($this->keyA, 'no-debe-salir-en-pantalla');

        $this->artisan('cobros:reencrypt-credentials', [
            '--from' => $this->keyA,
            '--to' => $this->keyB,
        ])
            ->doesntExpectOutputToContain('no-debe-salir-en-pantalla')
            ->assertSuccessful();
    }

    public function test_la_llave_se_normaliza_aunque_venga_sin_prefijo_base64(): void
    {
        $credential = $this->seedCredentialWith($this->keyA, 'secreto');

        $this->artisan('cobros:reencrypt-credentials', [
            '--from' => Str::after($this->keyA, 'base64:'),
            '--to' => Str::after($this->keyB, 'base64:'),
        ])->assertSuccessful();

        $this->assertSame('secreto', $this->decryptRaw($credential->refresh(), $this->keyB)['password'] ?? null);
    }
}
