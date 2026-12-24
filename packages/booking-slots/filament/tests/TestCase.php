<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
use BookingSlots\Core\Contracts\OccupancyProvider;
use BookingSlots\Filament\BookingSlotsFilamentServiceProvider;
use BookingSlots\Filament\Tests\Fixtures\ArrayOccupancyProvider;
use BookingSlots\Filament\Tests\Fixtures\TestPanelProvider;
use BookingSlots\Filament\Tests\Fixtures\User;
use Filament\Actions\ActionsServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Forms\FormsServiceProvider;
use Filament\Infolists\InfolistsServiceProvider;
use Filament\Notifications\NotificationsServiceProvider;
use Filament\Schemas\SchemasServiceProvider;
use Filament\Support\SupportServiceProvider;
use Filament\Tables\TablesServiceProvider;
use Filament\Widgets\WidgetsServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected ArrayOccupancyProvider $occupancy;

    /** @var list<string> */
    protected array $temporaryPaths = [];

    protected function setUp(): void
    {
        $this->occupancy = new ArrayOccupancyProvider;

        parent::setUp();

        app()->setLocale('es');

        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();

        $migrationsPath = $this->temporaryPath('migrations');

        File::ensureDirectoryExists($migrationsPath);
        File::copy(
            __DIR__.'/../database/migrations/create_booking_slots_tables.php.stub',
            $migrationsPath.'/0001_01_01_000000_create_booking_slots_tables.php',
        );

        $this->loadMigrationsFrom($migrationsPath);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryPaths as $path) {
            File::deleteDirectory($path);
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [
            BladeHeroiconsServiceProvider::class,
            BladeIconsServiceProvider::class,
            ActionsServiceProvider::class,
            FilamentServiceProvider::class,
            FormsServiceProvider::class,
            InfolistsServiceProvider::class,
            NotificationsServiceProvider::class,
            SchemasServiceProvider::class,
            SupportServiceProvider::class,
            TablesServiceProvider::class,
            WidgetsServiceProvider::class,
            LivewireServiceProvider::class,
            TestPanelProvider::class,
            BookingSlotsFilamentServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'testing');
        // Clave aleatoria por ejecución: no se versiona ninguna APP_KEY, ni siquiera de prueba.
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));

        $app['config']->set('view.paths', [
            ...(array) $app['config']->get('view.paths', []),
            __DIR__.'/Fixtures/views',
        ]);
    }

    protected function defineEnvironment($app): void
    {
        $app->instance(OccupancyProvider::class, $this->occupancy);

        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function temporaryPath(string $name): string
    {
        $path = sys_get_temp_dir().'/booking-slots-tests-'.getmypid().'-'.$name;
        $this->temporaryPaths[] = $path;

        return $path;
    }
}
