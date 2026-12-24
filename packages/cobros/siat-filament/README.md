# walter-202/filament-cobros-siat

Plugin **Filament 5** para facturación electrónica **SIAT Bolivia** sobre `walter-202/cobros-siat`.

## Componentes incluidos

- `SiatFilamentPlugin`: registra recurso y página con resolvers opcionales de sedes y autorización.
- `SiatCredentialsPage`: gestión de NIT, catálogo SIN, sector (1 o 17), token delegado cifrado (nunca re-expuesto al DOM) y renovación CUIS/CUFD.
- `SiatInvoiceResource`: bandeja en solo lectura de facturas SIAT con acciones *Consultar estado* y *Descargar XML*.
- `EmitSiatInvoiceAction`: acción reutilizable para emitir factura SIAT desde cualquier tabla o vista de `Charge`.
