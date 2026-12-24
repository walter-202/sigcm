# walter-202/laravel-whatsapp

Canal de notificaciones **WhatsApp Cloud API** (Meta Graph API) para Laravel 13, agnóstico a la aplicación anfitriona y con credenciales cifradas aisladas por sede/tenant.

## Capacidades

- **Aislamiento multi-sede:** cada sede almacena su `phone_number_id` y `token` cifrado (`encrypted:array`) en `whatsapp_credentials`; el fallback a `.env` está desactivado por defecto para impedir mezclas silenciosas entre sedes.
- **Normalización telefónica Bolivia / E.164:** `PhoneNormalizer` convierte celulares bolivianos locales (`7012-3456`, `69876543`) a `59170123456`.
- **Texto y plantillas aprobadas:** `WhatsAppMessage::text()` y `WhatsAppMessage::template()`.
- **Canal nativo de Laravel Notifications:** `WhatsAppChannel` con eventos `WhatsAppMessageSent` y `WhatsAppMessageFailed`.

## Verificación

```bash
composer install
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit
```
