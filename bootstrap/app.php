<?php

use App\Http\Middleware\SecurityHeaders;
use Filament\Facades\Filament;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->web(append: [SecurityHeaders::class]);

        // La app no tiene ruta `login` (solo el panel Filament): sin esto, un
        // invitado a una ruta con `auth` recibía 500 «Route [login] not
        // defined», por ejemplo en los comprobantes de cobro.
        $middleware->redirectGuestsTo(fn (): string => Filament::getPanel('admin')->getLoginUrl());
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
