# Restauración conjunta de base y documentos

## Preparar el corte

La clínica debe elegir un servicio con copias automáticas y recuperación a un punto en el tiempo, y almacenamiento privado persistente con versiones. Confirmar con el proveedor la retención y ensayar el rescate antes de recibir datos reales. Los objetivos de #42 son una pérdida máxima de 24 horas y recuperar el servicio en 4 horas. Medirlos desde el incidente y documentar el último registro recuperable y la primera lectura verificada.

La migración de integridad es aditiva. Aplicarla antes de activar la nueva versión. Evitar retroceder el esquema una vez guardadas huellas o referencias externas. Volver a una aplicación que solo conoce el disco local impediría abrir los documentos nuevos de S3.

- Las altas del panel guardan disco, ruta, MIME, tamaño y SHA-256. El valor por defecto de `CLINICAL_DOCUMENTS_DISK` es `local`. En producción, configurar `s3` con un bucket privado, versionado y acceso restringido. Validar el proveedor en preproducción. La aplicación comprueba los bytes y los entrega en una descarga autenticada, sin publicar enlaces al objeto.
- Cada documento conserva el disco de origen. Los históricos sin huella siguen en `local` y se identifican en la tabla. Mantener el volumen `SIGCM_PRIVATE_ROOT` para ellos y para los comprobantes. Cambiar el disco predeterminado no mueve archivos. Un archivo antiguo solo puede cotejarse con una referencia independiente del corte original.
- Congelar las escrituras o registrar un punto de corte coordinado. Conservar juntos el identificador de versión del código, la hora UTC, la copia lógica, el inventario con versiones y huellas de los objetos privados y la referencia a la clave de aplicación bajo custodia separada.

## Ensayar sin afectar a usuarios

1. En un entorno aislado y sin tráfico saliente, seguir la [verificación y restauración de PostgreSQL](operacion/despliegue-y-seguridad.md#5-comprobación-y-restauración-de-respaldos). Usar una base vacía de PostgreSQL 17 y mantener desactivados correo, colas, tareas programadas y proveedores externos.
2. Restituir cada volumen o bucket en un destino privado de prueba. Comprobar que las rutas y versiones corresponden al mismo corte. Reaplicar el rol de aplicación con [permisos mínimos](../sql/03_rol_aplicacion_minimos_privilegios.sql) y verificar filas, restricciones, secuencias y adjuntos contra el inventario.
3. Como médico autorizado, abrir Pacientes → Documentos, descargar una muestra conocida y comprobar que la bitácora registra la solicitud. Verificar que recepción no ve la pestaña. Una discrepancia o ausencia bloquea la descarga. Revisar Accesos clínicos por ID, conservar la evidencia y recuperar la versión correcta antes de reabrir el servicio. Nunca reemplazar una huella con la del archivo cuestionado.
4. Registrar tiempos, incidencias y aprobación del responsable. Mantener aislado el destino si falta un objeto, no coinciden las huellas o falla cualquier control. Un ensayo correcto no autoriza conmutar producción.

## Evidencia de laboratorio del 26 de diciembre de 2026 UTC

Se comprobó en dos clústeres locales desechables la lectura de un adjunto sintético con rol limitado y una escritura posterior. La prueba rechazó un archivo modificado del mismo tamaño y un volcado truncado. La prueba de Filament usa un disco S3 simulado y vuelve a crear su adaptador antes de descargar.

El flujo CI ejecuta el ensayo en dos trabajos independientes. Del contenedor recién migrado toma solo la estructura. En otra base vacía crea una cuenta inactiva, un paciente ficticio y un adjunto aleatorio de prueba. Transfiere exclusivamente el volcado de esa muestra y su archivo de texto por GitHub Actions con retención de un día. Otro runner verifica la huella de transporte, restaura en un clúster distinto y coteja los datos. Nunca alimentar este flujo con copias de la clínica. Sigue pendiente medir los objetivos con volumen representativo y almacenamiento de contingencia autorizado.
