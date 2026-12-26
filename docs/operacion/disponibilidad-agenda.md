# Disponibilidad por médico y sede

En **Configuración → Agenda**, el administrador define el horario general y puede restringirlo por profesional y sede.

1. En **Horario de atención**, guarda un tramo por cada período continuo. Por ejemplo, de 08:00 a 12:00 y de 14:00 a 18:00. Una cita debe caber entera en un tramo.
2. En **Horarios por médico y sede**, agrega los días y tramos de trabajo de cada profesional. Al crear el primer tramo para una combinación de médico y sede, los días omitidos quedan cerrados para esa combinación. Si eliminas todos sus tramos, el médico vuelve a heredar el horario general en esa sede.
3. En **Feriados y ausencias**, elige una fecha local. Deja la sede vacía para cerrar todas las sedes, selecciona solo sede para cerrar una o selecciona también médico para registrar su ausencia allí. Sin horas se bloquea todo el día. Con horas se bloquea únicamente ese intervalo. Un cierre de 10:00 a 10:30 permite citas que terminan a las 10:00 o empiezan a las 10:30.
4. Guarda y revisa las citas existentes. **Los cierres conservan las reservas previas.** Si hay que moverlas, usa Reprogramar y registra el motivo. Las ofertas de la lista de espera se vuelven a comprobar al confirmarlas.

La validación se aplica al reservar, reasignar profesional, reprogramar y ofrecer o confirmar turnos de espera. Las anotaciones sin cambio de médico conservan la reserva. La vista de calendario muestra el horario general y verifica las restricciones al guardar. Los feriados se cargan manualmente.

## Actualización y prueba

La migración de ajustes `2026_12_25_201609_add_doctor_availability_windows_and_closures` agrega `agenda.doctor_windows` y `agenda.closures` vacías. Completa la migración antes de guardar ajustes. La lectura sin esas claves conserva el horario general. Revertir la migración elimina ambas listas, incluidas las reglas que se hayan configurado.

Para verificar el comportamiento en una base de pruebas PostgreSQL con semillas sintéticas, ejecuta `php artisan test --compact tests/Feature/Agenda/DisponibilidadPorProfesionalTest.php`.
