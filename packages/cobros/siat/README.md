# walter-202/cobros-siat

Paquete de facturación electrónica **SIAT Bolivia** (modalidad computarizada en línea, **Sector 1 Compra-Venta** y **Sector 17 Hospitales/Clínicas**) construido sobre `walter-202/laravel-cobros`.

## Capacidades

- **Agnóstico a la aplicación:** no depende de modelos `Patient`, `Site` ni `Clinic`; recibe DTOs `final readonly` (`SiatBuyer`, `SiatInvoiceItem`, `SiatHospitalMetadata`, `SiatEmitRequest`).
- **Aislamiento multi-sede:** reutiliza `cobros_credentials` (`driver = 'siat'`) con token delegado cifrado en `payload` y configuración fiscal/CUIS/CUFD en `public_config`.
- **Algoritmo oficial CUF:** 53 dígitos + Módulo 11 + Base 16 + código de control CUFD.
- **XML limpio sin PHI clínico:** genera `facturaComputarizadaCompraVenta` (sector 1) y `facturaComputarizadaHospitalClinica` (sector 17) solo con datos fiscales/administrativos.
- **Resiliencia operativa:** SIAT nunca altera el cobro pagado; los fallos SOAP quedan registrados en `cobros_siat_invoices` (`failed`) y soporta emisión en cola (`EmitSiatInvoiceJob`) y consulta de facturas observadas (`consult`).

## Verificación

```bash
composer install
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit
```
