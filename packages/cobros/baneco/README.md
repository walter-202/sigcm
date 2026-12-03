# walter-202/cobros-baneco

Driver de **Baneco QR Simple** para el núcleo [`walter-202/laravel-cobros`](../core).

Genera el QR de cobro, consulta su estado, anula QRs no pagados y recibe los
avisos del banco. Nunca marca un cobro como pagado por un aviso: solo el estado
que devuelve el banco lo hace.

## Instalación

El paquete se resuelve por `path` desde `sigcm`, así que no se publica aparte.
Los requisitos de credenciales se cargan por comercio desde `cobros_credentials`:

| Clave | Secreta | Uso |
|---|---|---|
| `username` | no | Usuario del comercio en Baneco. |
| `password` | sí | Contraseña del comercio. |
| `aes_key` | sí | Hexadecimal de 64 caracteres; cifra los campos sensibles. |
| `account_credit` | no | Cuenta de abono. |
| `branch_code` | no | Código de sucursal; se envía por sede. |
| `base_url` | no | URL de Baneco. HTTPS obligatorio; DESA se rechaza en producción. |

`base_url` viaja en `public_config`; el resto de claves no secretas pueden ir
también ahí. El payload de credenciales nunca se imprime.

## Estados del banco

| Código | Significado | Estado normalizado |
|---|---|---|
| `0` | Pendiente | `pending` |
| `1` | Pagado | `paid` |
| `9` | Anulado | `cancelled` |
| otro | No documentado | `unknown` (va a revisión) |

## Avisos del banco

Baneco publica a `qrsimple/notifyPaymentQR`. El provider la monta como
`POST /cobros/webhooks/qrsimple/notifyPaymentQR` con el middleware de webhooks
del núcleo.

- Sin firma → `UnsignedNeedsPoll`: el núcleo consulta el estado.
- Con firma válida (`X-Baneco-Signature`, HMAC-SHA256 con `webhook_secret`) →
  `Signed`, y el núcleo **igual** consulta antes de acreditar.
- Firma presente pero inválida → `Invalid`: se descarta.

## Reglas que no se relajan

1. **El reloj local nunca rechaza un pago.** El vencimiento del QR dispara una
   anulación y una reconsulta; el cobro solo se cierra con el estado del banco.
2. **Regenerar exige anulación confirmada.** Si el banco no responde `9`, se
   lanza `Rejected` y no se genera otro QR.
3. **Si el banco dice pagado, se aplica.** Aunque el cobro se hubiera rechazado
   localmente, el driver informa `paid` y el núcleo lo manda a revisión.
4. **Sin HTTP dentro de transacciones con bloqueo.** El driver no abre
   transacciones; el núcleo llama fuera de `lockForUpdate`.
5. **El monto nunca pasa por `float`.** Viaja como texto decimal (`"150.00"`,
   punto decimal, sin separador de miles).
6. **El mensaje crudo del banco no se muestra al usuario.** Se traduce a
   `lang/es/messages.php` y el original queda en el log con su código.

## Pruebas

```bash
composer install
DB_DATABASE=db_sigcm_test DB_USERNAME=postgres DB_PASSWORD=postgres vendor/bin/phpunit
```

Usa `Http::fake`: ninguna prueba toca el banco real ni necesita credenciales.
La suite cubre el contrato del núcleo (`GatewayContractTests`), el cliente (auth
cacheada, 401 con re-login, DESA bloqueado), la cripto AES, los estados y las
reglas de negocio a través de `ChargeFlow`.
