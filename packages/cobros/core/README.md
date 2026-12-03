# walter-202/laravel-cobros

Núcleo de cobros de SIGCM: cobros, pagos, credenciales de banco cifradas y el
flujo QR. Es un paquete Composer local que vive en `packages/cobros/core` y que
se puede extraer a su propio repositorio sin reescribir la aplicación.

## Qué incluye

| Pieza | Qué resuelve |
|---|---|
| `Money` | Montos en **centavos** (int) con moneda ISO; parsea `150.00` y `150,00`; nunca usa floats. Formato `Bs 150,00`. |
| `Contracts\Gateway` + capacidades | Contratos pequeños por capacidad (QR, consulta, anulación, avisos, extractos, lotes, cuentas). Cada banco implementa solo lo que sabe. |
| `Support\FakeGateway` | Banco falso con escenarios (timeout, pago tardío, estado desconocido, anulación rechazada) y aserciones. |
| `Models\{Charge,Payment,Credential,…}` | Tablas `cobros_*`, tenant por columna configurable y secretos con `encrypted:array`. |
| `Support\ChargeFlow` | Flujo QR en tres fases; el reloj local nunca rechaza un pago. |
| `Models\Concerns\Billable` | `$patient->charge(...)` y `$patient->charges()`. |
| `Console\*` | `cobros:poll`, `cobros:doctor` y `cobros:reencrypt-credentials`. |

## Instalación en sigcm

`sigcm` ya declara el repositorio `path` y el `require` en su `composer.json`:

```json
"repositories": [
    { "type": "path", "url": "packages/cobros/core", "options": { "symlink": true } }
],
"require": {
    "walter-202/laravel-cobros": "*@dev"
}
```

```bash
composer install
php artisan migrate
```

El `CobrosServiceProvider` del paquete publica `config/cobros.php`, carga las
migraciones, registra la fachada `Cobros`, los comandos y la ruta de avisos.

## Uso

```php
use Walter\Cobros\Money;

// Cobro en efectivo desde cualquier modelo que use Billable (Patient en sigcm).
$charge = $patient->charge(Money::ofDecimal('150.00'), 'Consulta médica', 'CITA-42');

$charge->recordPayment(Money::ofDecimal('150.00'));

// Cobro con QR: el pago nace `processing` y se resuelve consultando el banco.
$payment = $charge->payWithQr();
app(\Walter\Cobros\Support\ChargeFlow::class)->poll($payment);
```

### Tenant

La columna del tenant se configura en `config/cobros.php` (`site_id` en sigcm).
La app registra un `TenantResolver` (en sigcm, `App\Support\Cobros\CurrentSiteTenantResolver`)
y los modelos filtran solos.

### Credenciales

Se guardan en `cobros_credentials.payload` con el cast `encrypted:array`, es decir
**cifradas con `APP_KEY`**. El `payload` está oculto en el modelo y nunca se
serializa. Si se rota `APP_KEY`, se re-cifra con:

```bash
php artisan cobros:reencrypt-credentials --from=<llave-vieja> --to=<llave-nueva>
```

## Cómo se extrae

Hoy el paquete es una carpeta del monorepo consumida por `path` + symlink. Cuando
se decida publicarlo:

1. Crear el repositorio `walter-202/laravel-cobros` con el contenido de
   `packages/cobros/core`.
2. Etiquetar `v0.1.0` y sustituir en sigcm el repositorio `path` por VCS o
   Packagist:
   ```json
   "require": { "walter-202/laravel-cobros": "^0.1" }
   ```
3. Quitar el `path` repository y fijar `composer.lock`.
4. El `path` con `symlink: true` queda solo para desarrollo local.

Los tests del paquete corren con Orchestra Testbench y, **por defecto, en SQLite
en memoria**: no tocan ninguna base compartida ni el puerto 5432.

```bash
cd packages/cobros/core
composer install
vendor/bin/phpunit          # SQLite :memory:
vendor/bin/phpstan analyse
```

Para correrlos contra PostgreSQL (lo que hace CI/QA), exporta las variables y
usa una base **propia** terminada en `_test`; nunca `db_sigcm`,
`db_sigcm_test` ni el puerto 5432 de la máquina compartida:

```bash
DB_CONNECTION=pgsql \
DB_PORT=5441 \
DB_DATABASE=db_cobros_core_test \
DB_USERNAME=<rol> \
DB_PASSWORD=<clave> \
vendor/bin/phpunit
```

La base debe existir y estar vacía: la suite la migra y la vacía entre pruebas
(`RefreshDatabase`). El nombre por defecto en PostgreSQL es
`db_cobros_core_test`; si no se indica `DB_DATABASE`, se usa ese, nunca
`db_sigcm_test`.

## Programación

`cobros:poll` queda programado por el propio paquete cada minuto y con
`withoutOverlapping()`; no hay que añadir nada al `Kernel` de la app. Para
desactivarlo (por ejemplo si la app lo corre por su cuenta):

```dotenv
COBROS_SCHEDULE_POLL=false
```

Requiere que el scheduler de la app esté corriendo
(`php artisan schedule:work` en local, cron en producción).

## Límites y allowlist

- **Llamadas salientes**: se limitan por *driver + tenant* (`cobros.rate_limit`,
  por defecto 60 por minuto) con el `RateLimiter` de Laravel. Al excederse se
  lanza `Rejected` con código `RATE_LIMITED`.
- **Avisos entrantes**: `cobros.webhooks.allowed_ips` acepta IPs o rangos CIDR
  por driver (`['baneco' => ['10.0.0.0/8']]`). Lista vacía = no restringe; una IP
  fuera de la lista recibe 403 y el aviso no se guarda.

## Reglas que no se cambian

- Montos siempre en centavos y en BOB. `Money::ofDecimal()` acepta `int` de
  centavos o **cadena** decimal; los `float` se rechazan a propósito porque ya
  perdieron precisión al llegar y redondearlos escondería el error.
- El reloj local nunca rechaza un pago: como mucho anula y reconsulta.
- Un aviso del banco no marca pagado por sí solo: se consulta el estado.
- Ningún secreto se escribe en logs, en `payload` sin cifrar ni en la API.
