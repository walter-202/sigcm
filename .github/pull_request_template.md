<!-- Un issue = un PR. Usa "Refs #N" (no "Closes #N"). Rama: agent/<modelo>/<issue>-<slug>. Abre el PR como draft hacia la rama base de tu prompt (nunca main). -->

## Issue
Refs #

## Qué cambia (2 a 5 viñetas)
-

## Archivos tocados
<!-- Deben ser los de la tarea. Si agregaste uno más, di por qué. -->
-

## Criterios de aceptación
<!-- Copia los del issue y marca ✅ o ❌ -->
- [ ]

## Pruebas que corrí (comando exacto y resultado)
```
```
Lo que NO corrí y por qué:

## Cómo verificar a mano en la UI
<!-- Ruta, rol (super_admin / medico / recepcion) y datos de prueba -->
1.

## Riesgos / migraciones
- [ ] Sin migraciones
- [ ] Migración nueva reversible (nombre: ...)
- [ ] Toca permisos o Policies

## Definición de hecho
- [ ] Pint sin cambios pendientes (`vendor/bin/pint --dirty --format agent`)
- [ ] Sin `DB::` nuevo en `app/Filament`; textos por `lang/es`
- [ ] Sin secretos, `.env` ni datos personales en el diff
- [ ] No se tocó `main`, no se cerraron issues
