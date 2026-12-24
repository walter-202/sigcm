<?php

declare(strict_types=1);

namespace Walter\Cobros\Siat\Filament\Tests;

use BladeUI\Heroicons\BladeHeroiconsServiceProvider;
use BladeUI\Icons\BladeIconsServiceProvider;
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
use Illuminate\Support\Facades\Schema;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Walter\Cobros\CobrosServiceProvider;
use Walter\Cobros\Siat\Filament\SiatFilamentServiceProvider;
use Walter\Cobros\Siat\Filament\Tests\Fixtures\TestPanelProvider;
use Walter\Cobros\Siat\Filament\Tests\Fixtures\User;
use Walter\Cobros\Siat\SiatServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');

        Filament::setCurrentPanel('admin');
        Filament::bootCurrentPanel();

        $this->loadMigrationsFrom(__DIR__.'/../../core/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../../siat/database/migrations');

        if (! Schema::hasTable('users')) {
            Schema::create('users', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email')->unique();
                $table->string('password');
                $table->timestamps();
            });
        }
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
            CobrosServiceProvider::class,
            SiatServiceProvider::class,
            SiatFilamentServiceProvider::class,
            TestPanelProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('app.locale', 'es');
        $app['config']->set('app.fallback_locale', 'es');
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('cobros.tenant.column', 'site_id');
    }

    protected function actingAsAdmin(): User
    {
        /** @var User $user */
        $user = User::query()->create([
            'name' => 'Admin SIAT',
            'email' => 'admin-siat@example.com',
            'password' => bcrypt('secret'),
        ]);

        $this->actingAs($user);

        return $user;
    }
}
