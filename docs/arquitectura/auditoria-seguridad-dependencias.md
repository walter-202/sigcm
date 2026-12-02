# Auditoría de seguridad de dependencias (issue #52)

Fecha: 2 de diciembre de 2026 (America/Caracas). Rama base: `orq/integracion` @ 69e9658. Comando: `composer audit`.

## Resultado

`composer audit` pasó de **25 avisos en 12 paquetes** a **0 avisos**. No queda ninguno pendiente de justificar.

## Antes → después (paquetes con aviso)

| Paquete | Antes | Avisos (resumen) | Después |
|---|---|---|---|
| `filament/actions` | 5.11.4 | Atributos pivot ocultos; bypass de autorización de acciones montadas; inyección de fórmulas en exportaciones; `CreateAction` sobre un registro existente; schemas deshabilitados que persisten estado | 5.12.4, resuelto |
| `filament/filament` | 5.11.4 | Verificación de email en cola; enumeración de emails en el login; mezcla de tenancy en peticiones Livewire | 5.12.4, resuelto |
| `filament/forms` | 5.11.4 | XSS en RichEditor (entrada, menciones, adjuntos); atributos pivot; claves repetidas en ítems | 5.12.4, resuelto |
| `filament/notifications` | 5.11.4 | Agotamiento de recursos por payload | 5.12.4, resuelto |
| `filament/schemas` y `filament/tables` | 5.11.4 | Bypass de autorización de acciones montadas; atributos pivot (tables) | 5.12.4, resuelto |
| `filament/support` | 5.11.4 | Inyección CSS vía paleta de colores | 5.12.4, resuelto |
| `league/csv` | 9.29.0 | DoS en `CharsetConverter` (GHSA-m9j4-54gj-jvf8) | 9.30.1, resuelto (parche mínimo: 9.29.1) |
| `symfony/html-sanitizer` | 7.4.23 | CVE-2026-133756 (meta refresh) | 7.4.25, resuelto |
| `symfony/http-kernel` | 7.4.23 | CVE-2026-133743 (cabeceras Forwarded en `asset()` / `absolute_url()`) | 7.4.25, resuelto |
| `symfony/mailer` | 7.4.22 | CVE-2026-133751 y CVE-2026-133755 (`require_tls` / STARTTLS) | 7.4.24, resuelto |
| `symfony/routing` | 7.4.23 | CVE-2026-133746 y CVE-2026-133754 (host en URLs generadas) | 7.4.24, resuelto |

Filament y subpaquetes quedan en **5.12.4** (`composer.json`: `^5.12.4`). Symfony se mantiene en **7.4.x** (no 8), con restricciones directas `^7.4` / `^7.4.24` para que un `composer update -W` no suba a 8.x. Livewire pasa a 4.4.11. Laravel permanece en 13.42.0.

El recuento (25 avisos / 12 paquetes) es el de esta fecha sobre `orq/integracion`; el issue mencionaba 24/11 sobre `main`.
