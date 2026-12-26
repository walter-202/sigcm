# walter-202/filament-cobros-siat

Plugin **Filament 5** para facturación electrónica **SIAT Bolivia** sobre `walter-202/cobros-siat`.

## Componentes incluidos

- `SiatFilamentPlugin`: registra recurso y página con resolvers opcionales de sedes y autorización.
- `SiatCredentialsPage`: gestión de NIT, catálogo SIN, sector (1 o 17), token delegado cifrado (nunca re-expuesto al DOM) y renovación CUIS/CUFD.
- `SiatInvoiceResource`: bandeja en solo lectura de facturas SIAT con acciones *Consultar estado* y *Descargar XML*.
- `EmitSiatInvoiceAction`: acción reutilizable para emitir factura SIAT desde cualquier tabla o vista de `Charge`.

### Detalle fiscal de hospitales y clínicas

La acción reutilizable solo ofrece el sector 17 cuando la aplicación aporta `hospitalItemsResolver`, un cierre que recibe el `Charge` pagado y devuelve una lista no vacía de `SiatInvoiceItem` de esa sede y ese cobro. Cada ítem debe incluir `nroQuirofanoSalaOperaciones`, `nombreApellidoMedico` y `nitDocumentoMedico` de una fuente fiscal autorizada del servidor. La acción ignora esos campos en el formulario. El sector 1 conserva su flujo habitual.

El panel configurado con `readOnlyBySite()` bloquea esta acción tanto al mostrarla como al ejecutarla. El integrador debe autorizar la emisión por rol y limitar los cobros disponibles a la sede del usuario.
