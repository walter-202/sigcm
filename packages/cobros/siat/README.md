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

## Comprobación local del sector 17

El [SIN publica la tabla de campos del sector 17](https://siatinfo.impuestos.gob.bo/index.php/facturacion-en-linea/archivos-xml-xsd-de-facturas-electronicas/factura-hospitales-clinicas) y el [ZIP con XML y XSD](https://siatinfo.impuestos.gob.bo/images/archivos_tecnicos/archivos_apoyo/HospitalClinicaXML.zip). El 26 de diciembre de 2026 UTC se revisó el esquema **computarizado**, sin importaciones ni inclusiones. El comentario del archivo indica versión 23/08/2021.

| Archivo | SHA-256 |
| --- | --- |
| HospitalClinicaXML.zip | `2b4596d0c6637157e8ea5f5b388f2e77818b0008aba2d07b2d36ce71ddc667a6` |
| facturaComputarizadaHospitalClinica.xsd | `3700eef32ccfaad353dc076b941d3766a8d6ca7f1951abe10f09d4644e9e3018` |
| XML ficticio generado por `SiatSector17Validation::fixture()` | `a96e9dfbd4fb06c1d392d07aeb67b8ee9511b5faf3f20c5d012ec20570f3c723` |

Desde la raíz de SIGCM puedes validar la muestra con una copia local del esquema. El comando solo genera la muestra en memoria e imprime las huellas y el resultado. No usa credenciales ni genera registros fiscales.

~~~bash
php artisan sigcm:siat-validar-sector17 --xsd=/ruta/facturaComputarizadaHospitalClinica.xsd
~~~

Desde este paquete, tras descargar el ZIP oficial y verificar su huella, extrae el esquema sin cambiar los saltos de línea. La prueba de contrato es explícita y requiere esa copia local. La suite habitual comprueba la huella de la muestra y los campos nulos sin descargas.

```bash
sha256sum HospitalClinicaXML.zip
unzip -p HospitalClinicaXML.zip facturaComputarizadaHospitalClinica.xsd > facturaComputarizadaHospitalClinica.xsd
SIAT_SECTOR_17_XSD="$PWD/facturaComputarizadaHospitalClinica.xsd" vendor/bin/phpunit tests/Contract
```

`SiatSector17Validation::validate($xml, $xsd)` recibe ambos contenidos en memoria. Rechaza esquemas distintos al revisado, documentos con DTD y XML inválido. Si el SIN actualiza los archivos, revisa el nuevo contrato y sus dependencias antes de cambiar las huellas. Esta comprobación cubre la estructura de una muestra ficticia. Siguen pendientes la verificación de catálogos, CUIS y CUFD reales de piloto, aceptación remota y autorización del SIN. No se activa la emisión al ejecutar la prueba.

Cada ítem del sector 17 requiere el número de quirófano o gabinete (1 a 9999), nombre del médico y su NIT o código de dependiente. Se rechaza la emisión si faltan, antes de pedir códigos. Los elementos anulables sin valor se incluyen en su posición con `xsi:nil="true"`. El pago por tarjeta del sector 17 queda bloqueado hasta admitir el número ofuscado que exige el SIN. No suministres números completos ni datos clínicos en el detalle.
