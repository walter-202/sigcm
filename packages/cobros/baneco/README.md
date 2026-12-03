# walter-202/cobros-baneco

Driver de **Baneco QR Simple** (API Market v1.3.0) para el núcleo
[`walter-202/laravel-cobros`](../core).

Genera el QR de cobro, consulta su estado, anula QRs no pagados y recibe los
avisos del banco. Nunca marca un cobro como pagado por un aviso: solo el estado
que devuelve el banco lo hace.

## Protocolo

Endpoints reales del banco:

| Operación | Llamada | Respuesta |
|---|---|---|
| Login | `POST {base}/api/authentication/authenticate` con `{userName, password}` | `{responseCode: 0, token}` |
| Crear QR | `POST {base}/api/qrsimple/generateQR` | `{responseCode: 0, qrId, qrImage}` |
| Estado | `GET {base}/api/qrsimple/v2/statusQR/{qrId}` | `{responseCode: 0, statusQrCode, payment[]}` |
| Anular | `DELETE {base}/api/qrsimple/cancelQR` con `{qrId}` | `{responseCode: 0}` |

Hosts: producción `https://apimkt.baneco.com.bo/ApiGateway`, DESA
`https://apimktdesa.baneco.com.bo/ApiGateway` (bloqueado en producción).

**`responseCode` es el resultado de la llamada, no el estado del cobro.**
`0` significa éxito; cualquier otro valor es un error de negocio y se traduce a
`BanecoRejected`. El estado sale solo de `statusQrCode`/`statusQRCode`.

## Instalación

El paquete se resuelve por `path` desde `sigcm`, así que no se publica aparte.
Las credenciales se cargan por comercio desde `cobros_credentials`:

| Clave | Secreta | Uso |
|---|---|---|
| `username` | no | Usuario del comercio en Baneco. |
| `password` | sí | Contraseña del comercio; se envía cifrada. |
| `aes_key` | sí | 32 caracteres tal como los entrega el banco. **No** es hexadecimal: se usan como 32 bytes UTF-8. |
| `account_credit` | no | Cuenta de abono; se envía cifrada en `generateQR`. |
| `branch_code` | no | Código de sucursal; se envía por sede. |
| `base_url` | no | URL de Baneco. HTTPS obligatorio; DESA se rechaza en producción. |
| `webhook_secret` | sí | Opcional: si se define, se valida la firma HMAC de los avisos. |

`base_url` viaja en `public_config`; el resto de claves no secretas pueden ir
también ahí. El payload de credenciales nunca se imprime.

## Estados del banco

| `statusQrCode` | Significado | Estado normalizado |
|---|---|---|
| `0` | Pendiente | `pending` |
| `1` | Pagado | `paid` |
| `9` | Anulado | `cancelled` |
| otro | No documentado | `unknown` (va a revisión) |

## Avisos del banco

Baneco publica a `qrsimple/notifyPaymentQR`. El provider monta
`POST /cobros/webhooks/qrsimple/notifyPaymentQR` con el middleware de webhooks
del núcleo, **incluida la allowlist de IP**: la ruta fija `driver = baneco` para
que `cobros.webhooks.allowed_ips['baneco']` se aplique.

- Sin firma → `UnsignedNeedsPoll`: el núcleo consulta el estado.
- Con firma válida (`X-Baneco-Signature`, HMAC-SHA256 con `webhook_secret`) →
  `Signed`, y el núcleo **igual** consulta antes de acreditar.
- Firma presente pero inválida → `Invalid`: se descarta.

El ack es siempre `{"responseCode": 0, "message": ""}` con HTTP 200, también
para un aviso descartado: así el banco no reintenta en bucle y no se revela al
emisor si su firma pasó. El motivo queda en el log de diagnóstico.

La sede llega como `?site_id=N` en la URL registrada en el banco. Sin sede, el
aviso no se atribuye a ningún comercio.

## Reglas que no se relajan

1. **El reloj local nunca rechaza un pago.** El vencimiento del QR dispara una
   anulación y una reconsulta; el cobro solo se cierra con el estado del banco.
2. **Regenerar exige anulación confirmada.** Si el banco no responde `9`, se
   lanza `Rejected` y no se genera otro QR.
3. **Si el banco dice pagado, se aplica.** Aunque el cobro se hubiera rechazado
   localmente, el driver informa `paid` y el núcleo lo manda a revisión.
4. **Sin HTTP dentro de transacciones con bloqueo.** El driver no abre
   transacciones; el núcleo llama fuera de `lockForUpdate`.
5. **El monto no se calcula con `float`.** Se compone desde los centavos con
   aritmética entera (`intdiv`/`%`); el único `float` es el número JSON que
   exige el banco en `amount`, creado en el límite del cable.
6. **El mensaje crudo del banco no se muestra al usuario.** Se traduce a
   `lang/es/messages.php`; el original no va al usuario, ni a la excepción, ni
   al log (solo se registra el código y un hash del mensaje).

## Pruebas y estática

```bash
composer install
DB_DATABASE=db_sigcm_test DB_USERNAME=postgres DB_PASSWORD=postgres vendor/bin/phpunit
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
```

Usa `Http::fake` con las URLs y formas reales: ninguna prueba toca el banco real
ni necesita credenciales. La suite cubre el contrato del núcleo
(`GatewayContractTests`), el cliente (auth cacheada, 401 con re-login, DESA
bloqueado, TTL desde el JWT), la cripto AES con el vector oficial, los estados,
los avisos con allowlist de IP y las reglas de negocio a través de `ChargeFlow`.
