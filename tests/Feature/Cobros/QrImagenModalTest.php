<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Charge;
use App\Models\Site;
use App\Models\User;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use Walter\Cobros\Filament\Livewire\QrChargePanel;
use Walter\Cobros\Filament\Support\QrImageResolver;
use Walter\Cobros\Models\Credential;
use Walter\Cobros\Models\Payment;

/**
 * B6 (ronda 3): el modal «Cobrar con QR» debe mostrar un QR escaneable.
 *
 * Se prueba por el camino real de la UI (`ViewCharge` → `mountAction`), que es
 * el que usa la recepcionista, inspeccionando el `<img>` que llega al navegador.
 */
class QrImagenModalTest extends TestCase
{
    /** PNG 1×1 válido: mismo formato que devuelve Baneco en `qrImage`. */
    private const string QR_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private Site $site;

    private User $recepcion;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Filament::setCurrentPanel('admin');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->site = Site::query()->orderBy('id')->firstOrFail();
        $this->recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
        $this->recepcion->syncRoles(['recepcion']);
        $this->recepcion->sites()->sync([$this->site->getKey()]);

        session([CurrentSite::SESSION_KEY => (int) $this->site->getKey()]);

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
    private function credencial(string $driver, array $payload): Credential
    {
        $credential = Credential::query()
            ->withoutGlobalScope('cobros_tenant')
            ->where('site_id', $this->site->getKey())
            ->where('driver', $driver)
            ->where('environment', 'production')
            ->first();

        if ($credential instanceof Credential) {
            $credential->forceFill([
                'payload' => $payload,
                'public_config' => ['base_url' => (string) ($payload['base_url'] ?? '')],
                'is_active' => true,
            ])->save();

            return $credential;
        }

        $credential = new Credential([
            'driver' => $driver,
            'environment' => 'production',
            'payload' => $payload,
            'public_config' => ['base_url' => (string) ($payload['base_url'] ?? '')],
            'is_active' => true,
        ]);
        $credential->setAttribute('site_id', $this->site->getKey());
        $credential->save();

        return $credential;
    }

    private function fakeCredential(): Credential
    {
        return $this->credencial('fake', [
            'username' => 'demo',
            'password' => 'clave',
            'base_url' => 'https://sandbox.example.test',
        ]);
    }

    private function banecoCredential(): Credential
    {
        return $this->credencial('baneco', [
            'username' => 'comercio-1',
            'password' => 'secreto',
            'aes_key' => '40A318B299F245C2B697176723088629',
            'account_credit' => '1234567890',
            'branch_code' => '001',
            'base_url' => 'https://apimkt.baneco.com.bo/ApiGateway',
        ]);
    }

    private function cobro(int $cents = 15000): Charge
    {
        /** @var Charge $charge */
        $charge = Charge::query()->create([
            'site_id' => $this->site->getKey(),
            'concept' => 'Cobro con QR',
            'amount_cents' => $cents,
            'currency' => 'BOB',
            'status' => 'open',
        ]);

        return $charge;
    }

    /**
     * Abre el modal real y devuelve el `src` de la imagen del QR.
     */
    private function abrirModalYLeerSrc(Charge $charge): ?string
    {
        $this->actingAs($this->recepcion);

        $component = Livewire::test(ViewCharge::class, ['record' => $charge->getKey()])
            ->mountAction('cobrarConQr');

        // El modal monta el panel como componente Livewire hijo; `html()` del
        // padre no lo expande, así que se renderiza el panel con el mismo
        // `paymentId` que la acción guardó en sus argumentos.
        $paymentId = $component->instance()->getMountedAction()?->getArguments()['paymentId'] ?? null;

        $this->assertIsInt($paymentId, 'La acción no montó ningún pago para el panel.');

        $html = Livewire::test(QrChargePanel::class, [
            'paymentId' => $paymentId,
        ])->html();

        if (preg_match('/<img[^>]+src="([^"]+)"/', $html, $matches) !== 1) {
            return null;
        }

        return html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
    }

    private function assertEsPngDecodificable(?string $src, string $contexto): void
    {
        $this->assertNotNull($src, "{$contexto}: el modal no pintó ninguna imagen.");
        $this->assertStringStartsWith('data:image/png;base64,', (string) $src, "{$contexto}: el src debe ser un PNG embebido.");
        $this->assertStringNotContainsString('fake.invalid', (string) $src, "{$contexto}: no puede apuntar a un host muerto.");

        $binary = base64_decode(substr((string) $src, strlen('data:image/png;base64,')), true);

        $this->assertIsString($binary, "{$contexto}: base64 inválido.");

        $info = getimagesizefromstring($binary);

        $this->assertIsArray($info, "{$contexto}: el cuerpo no es una imagen.");
        $this->assertSame(IMAGETYPE_PNG, $info[2], "{$contexto}: la imagen debe ser PNG.");
        $this->assertGreaterThan(0, $info[0], "{$contexto}: ancho 0.");
        $this->assertGreaterThan(0, $info[1], "{$contexto}: alto 0.");
    }

    public function test_b6_el_modal_con_el_banco_de_pruebas_muestra_un_qr_png_decodificable(): void
    {
        $this->fakeCredential();
        $charge = $this->cobro();

        $src = $this->abrirModalYLeerSrc($charge);

        $this->assertEsPngDecodificable($src, 'fake');

        // El QR del banco de pruebas es un QR real (varios módulos), no un 1×1.
        $binary = base64_decode(substr((string) $src, strlen('data:image/png;base64,')), true);
        $info = getimagesizefromstring((string) $binary);

        $this->assertGreaterThan(10, $info[0]);
        $this->assertGreaterThan(10, $info[1]);
    }

    public function test_b6_el_modal_con_baneco_mapea_qr_image_a_data_uri_y_muestra_el_png(): void
    {
        $this->banecoCredential();
        $charge = $this->cobro();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'authenticate')) {
                return Http::response(['responseCode' => 0, 'token' => 'TOKEN']);
            }

            if (str_contains($request->url(), 'generateQR')) {
                return Http::response([
                    'responseCode' => 0,
                    'qrId' => 'QR-OFFICIAL-1',
                    'qrImage' => self::QR_PNG_BASE64,
                ]);
            }

            return Http::response(['responseCode' => 0, 'statusQrCode' => 0]);
        });

        $src = $this->abrirModalYLeerSrc($charge);

        $this->assertEsPngDecodificable($src, 'baneco');

        $payment = Payment::query()->where('charge_id', $charge->getKey())->firstOrFail();

        $this->assertSame('QR-OFFICIAL-1', $payment->getAttribute('external_id'));

        /** @var array<string, mixed> $metadata */
        $metadata = (array) $payment->getAttribute('metadata');

        $this->assertSame('data:image/png;base64,'.self::QR_PNG_BASE64, $metadata['qr_image_url'] ?? null);
        $this->assertNotSame(self::QR_PNG_BASE64, $metadata['qr_payload'] ?? null);
        $this->assertEmpty($metadata['qr_payload'] ?? null);
    }

    public function test_b6_el_resolvedor_descarta_urls_muertas_y_genera_desde_texto(): void
    {
        // Una URL a un host que no sirve el archivo no llega al `<img>`.
        $this->assertNull(QrImageResolver::resolve('https://fake.invalid/qr/FAKE-1.png', null));

        // Un payload de texto se convierte en un PNG real generado en servidor.
        $generado = QrImageResolver::resolve(null, 'fake-qr:ABC-123');

        $this->assertNotNull($generado);
        $this->assertStringStartsWith('data:image/png;base64,', (string) $generado);

        $info = getimagesizefromstring((string) base64_decode(substr((string) $generado, 22), true));
        $this->assertIsArray($info);
        $this->assertSame(IMAGETYPE_PNG, $info[2]);

        // Un PNG en base64 en el payload (mapeo antiguo de Baneco) también sirve.
        $desdePng = QrImageResolver::resolve(null, self::QR_PNG_BASE64);
        $this->assertSame('data:image/png;base64,'.self::QR_PNG_BASE64, $desdePng);
    }
}
