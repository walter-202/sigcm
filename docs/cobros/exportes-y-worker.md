# Exportes en cola y worker

Los exports nativos de Filament (`ExportAction`, incluido el reporte de caja de
#40) se generan en **cola**: la petición solo crea el registro en `exports` y el
archivo lo produce un job.

## Qué implica en cada entorno

| Entorno | `QUEUE_CONNECTION` | Qué hace falta |
|---|---|---|
| Local / CI | `sync` | Nada: el job corre dentro de la petición y el archivo está listo al responder. |
| Render (producción) | `sync` desde #35 | Igual que local; el export bloquea la petición mientras genera. |
| Producción con worker | `database` | Un proceso `php artisan queue:work --queue=default` corriendo, o los exports quedan en 0 filas. |

## Síntoma si falta el worker

La notificación de «exportación iniciada» aparece, pero nunca llega la de
«completada» y el archivo no se descarga. En la tabla `exports` quedan filas con
`completed_at` nulo.

## Cómo comprobarlo

```bash
php artisan config:show queue.default     # sync = no hace falta worker
php artisan queue:failed                 # trabajos fallidos
php artisan cobros:doctor                # valida el esquema del módulo
```

Si se decide usar `database` en producción, el worker debe correr con el mismo
usuario y permisos que el proceso web, porque escribe en `storage/app/private`.
