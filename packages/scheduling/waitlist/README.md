# walter-202/laravel-waitlist

Motor agnóstico de **lista de espera FIFO con prioridades y ofertas temporales** para Laravel 13, diseñado para integrarse con `booking-slots`, agendas médicas o reservas multi-sede.

## Capacidades

- **FIFO + prioridad:** atiende primero por `priority DESC` y luego por orden de llegada (`id ASC`).
- **Ofertas con TTL y reasignación automática:** si una oferta vence o el suscriptor sale (`leave`), `reconcileSlot` ofrece el cupo al siguiente en la cola y emite `WaitlistSlotOffered`.
- **Desacoplado del motor de agenda:** delega la verificación de cupo al contrato `SlotAvailabilityChecker`.
- **Comando `waitlist:process`:** limpia franjas pasadas, vence ofertas expiradas y reconcilia cupos.

## Verificación

```bash
composer install
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit
```
