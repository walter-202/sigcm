<?php

declare(strict_types=1);

namespace Walter\Cobros;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Walter\Cobros\Http\Middleware\ThrottleWebhooks;
use Walter\Cobros\Http\Middleware\VerifyWebhookIp;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Charge as ChargeModel;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Models\Payment as PaymentModel;
use Walter\Cobros\Support\FakeGateway;

/**
 * Provider del núcleo de cobros.
 *
 * Publica la configuración, registra la fachada `Cobros`, los comandos y las
 * migraciones. No conoce modelos de la aplicación anfitriona.
 */
class CobrosServiceProvider extends PackageServiceProvider
{
    /**
     * Modelo de cobro configurable por la app anfitriona.
     *
     * @var class-string<Charge>|null
     */
    public static ?string $chargeModel = null;

    /**
     * Modelo de pago configurable por la app anfitriona.
     *
     * @var class-string<Payment>|null
     */
    public static ?string $paymentModel = null;

    public function configurePackage(Package $package): void
    {
        $package
            ->name('cobros')
            ->hasConfigFile()
            ->hasTranslations()
            ->hasMigrations([
                '0001_01_01_000001_create_cobros_charges_table',
                '0001_01_01_000002_create_cobros_payments_table',
                '0001_01_01_000003_create_cobros_attempts_table',
                '0001_01_01_000004_create_cobros_webhook_calls_table',
                '0001_01_01_000005_create_cobros_credentials_table',
                '0001_01_01_000006_create_cobros_credential_audits_table',
                '0001_01_01_000007_add_payment_verification_columns',
            ])
            ->hasCommands([
                Console\PollChargesCommand::class,
                Console\DoctorCommand::class,
                Console\ReencryptCredentialsCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton('cobros', fn ($app): CobrosManager => new CobrosManager(
            $app,
            (array) $app['config']->get('cobros', []),
        ));

        $this->app->alias('cobros', CobrosManager::class);
    }

    public function packageBooted(): void
    {
        // Migraciones del paquete: se cargan directo para que `php artisan
        // migrate` las tome sin publicar archivos en la app anfitriona.
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $this->registerWebhookRoutes();
        $this->registerFakeDriver();
        $this->registerModels();
        $this->registerSchedule();
    }

    /**
     * Programa la consulta de pagos pendientes cada minuto.
     *
     * `withoutOverlapping()` evita que dos corridas se pisen cuando el banco
     * tarda más que el intervalo. La app anfitriona puede desactivarlo o
     * cambiarlo con `cobros.schedule.poll_enabled`.
     */
    private function registerSchedule(): void
    {
        if (! (bool) config('cobros.schedule.poll_enabled', true)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('cobros:poll')
                ->everyMinute()
                ->withoutOverlapping()
                ->name('cobros-poll');
        });
    }

    /**
     * Ruta de avisos con prefijo y middleware configurables.
     *
     * No se usa `hasRoute()` porque ese helper carga el archivo sin prefijo y
     * aquí el prefijo (`cobros/webhooks`) lo decide la configuración.
     */
    private function registerWebhookRoutes(): void
    {
        Route::group([
            'prefix' => (string) config('cobros.webhooks.prefix', 'cobros/webhooks'),
            'middleware' => [
                ...(array) config('cobros.webhooks.middleware', ['api']),
                VerifyWebhookIp::class,
                ThrottleWebhooks::class,
            ],
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../routes/webhooks.php');
        });
    }

    /**
     * Los modelos por defecto son los del paquete; la app puede reemplazarlos.
     *
     * @param  class-string<Charge>|null  $chargeModel
     * @param  class-string<Payment>|null  $paymentModel
     */
    public static function useModels(?string $chargeModel = null, ?string $paymentModel = null): void
    {
        static::$chargeModel = $chargeModel;
        static::$paymentModel = $paymentModel;
    }

    /**
     * Modelo de cobro de la app anfitriona (Cashier-style).
     *
     * @param  class-string<ChargeModel>  $model
     */
    public static function useChargeModel(string $model): void
    {
        static::$chargeModel = $model;
    }

    /**
     * Modelo de pago de la app anfitriona (Cashier-style).
     *
     * @param  class-string<PaymentModel>  $model
     */
    public static function usePaymentModel(string $model): void
    {
        static::$paymentModel = $model;
    }

    public static function chargeModel(): string
    {
        return static::$chargeModel ?? Charge::class;
    }

    public static function paymentModel(): string
    {
        return static::$paymentModel ?? Payment::class;
    }

    private function registerModels(): void
    {
        // Los modelos del paquete declaran su `$fillable` explícitamente; no se
        // toca el modo de guardado global de Eloquent (afectaría a toda la app).
    }

    /**
     * El driver `fake` existe siempre para pruebas y entornos locales.
     */
    private function registerFakeDriver(): void
    {
        /** @var CobrosManager $manager */
        $manager = $this->app->make('cobros');

        // Ojo: el closure lo invoca el manager, así que no puede usar `$this`
        // (sería el manager). Se captura el contenedor y se reutiliza una sola
        // instancia para que las pruebas puedan afirmar sobre el mismo fake.
        $container = $this->app;

        $container->singleton(FakeGateway::class);

        $manager->register('fake', static fn (): FakeGateway => $container->make(FakeGateway::class));
    }
}
