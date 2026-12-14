<?php

declare(strict_types=1);

namespace Walter\Cobros\Baneco;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Walter\Cobros\Baneco\Http\BanecoClient;
use Walter\Cobros\Baneco\Http\Controllers\NotifyPaymentQrController;
use Walter\Cobros\CobrosManager;
use Walter\Cobros\Http\Middleware\ThrottleWebhooks;
use Walter\Cobros\Http\Middleware\VerifyWebhookIp;

/**
 * Registro del driver Baneco (QR Simple) en el núcleo de cobros.
 *
 * El paquete no conoce la aplicación anfitriona: solo añade el driver al
 * manager, publica sus traducciones y expone la ruta del aviso del banco con
 * el alias `qrsimple/notifyPaymentQR`.
 *
 * La ruta del aviso se registra con `Route::post` dentro de este provider, sin
 * tocar `routes/web.php` de sigcm. El controlador solo normaliza el aviso y
 * delega en el núcleo, que decide si consulta el estado o lo descarta.
 */
final class BanecoServiceProvider extends ServiceProvider
{
    /**
     * Alias de la ruta del aviso, tal como lo publica el banco.
     */
    public const string NOTIFY_ROUTE = 'qrsimple/notifyPaymentQR';

    public function register(): void
    {
        $this->app->singleton(BanecoClient::class, fn (): BanecoClient => new BanecoClient);

        $this->app->singleton(BanecoGateway::class, fn ($app): BanecoGateway => new BanecoGateway(
            $app->make(BanecoClient::class),
        ));
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'walter-cobros-baneco');

        $this->registerDriver();
        $this->registerWebhookRoute();
    }

    /**
     * Añade `baneco` al manager de drivers del núcleo.
     */
    private function registerDriver(): void
    {
        if (! $this->app->bound('cobros')) {
            return;
        }

        /** @var CobrosManager $manager */
        $manager = $this->app->make('cobros');

        $manager->register('baneco', fn (): BanecoGateway => $this->app->make(BanecoGateway::class));
    }

    /**
     * Ruta del aviso del banco.
     *
     * Se monta en el prefijo de webhooks del núcleo (`cobros/webhooks`) y usa el
     * mismo `VerifyWebhookIp`: `->defaults('driver', 'baneco')` fija el driver
     * en los parámetros de la ruta para que el middleware encuentre
     * `allowed_ips['baneco']` (en el alias no hay segmento `{driver}`).
     */
    private function registerWebhookRoute(): void
    {
        $prefix = trim((string) config('cobros.webhooks.prefix', 'cobros/webhooks'), '/');
        $middleware = (array) config('cobros.webhooks.middleware', ['api']);

        Route::middleware([...$middleware, VerifyWebhookIp::class, ThrottleWebhooks::class])
            ->prefix($prefix)
            ->group(function (): void {
                Route::post(self::NOTIFY_ROUTE, NotifyPaymentQrController::class)
                    ->name('cobros.baneco.notify')
                    ->defaults('driver', BanecoGateway::NAME);
            });
    }
}
