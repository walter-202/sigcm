<?php

declare(strict_types=1);

namespace Walter\VoiceFormFill\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Walter\VoiceFormFill\VoiceFormFillServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [VoiceFormFillServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.locale', 'es');
        $app['config']->set('app.fallback_locale', 'es');
    }
}
