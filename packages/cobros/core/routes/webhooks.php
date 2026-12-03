<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Walter\Cobros\Http\Controllers\WebhookController;

/*
| Avisos de los bancos.
|
| El prefijo, el middleware y el throttle por driver+tenant se configuran en
| `config/cobros.php`; el nombre de ruta es estable para que cada driver lo
| registre con su propio alias (`qrsimple/notifyPaymentQR`, etc.).
*/
Route::post('{driver}/{tenant?}', WebhookController::class)
    ->name('cobros.webhooks.receive')
    ->where('driver', '[a-z0-9_-]+')
    ->where('tenant', '[0-9]+');
