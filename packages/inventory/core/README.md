# walter-202/laravel-inventory

Motor agnóstico de **inventario, lotes, vencimientos, kardex append-only y dispensación atómica** para Laravel 13, con soporte multi-sede (`site_id` configurable).

## Capacidades

- **Kardex append-only (`inventory_movements`):** cada ingreso, dispensación, ajuste o merma registra `balance_before`, `balance_after`, lote, actor y referencia polimórfica.
- **Dispensación atómica (`dispense` / `dispenseBatch`):** utiliza `lockForUpdate()`, rechaza stock insuficiente, ítems inactivos y **ítems vencidos de cualquier tipo** (medicamentos, materiales y consumibles).
- **Alertas operativas (`InventoryAlertQuery` y `inventory:check-alerts`):** stock bajo, agotados, vencidos y próximos a vencer por sede.

## Verificación

```bash
composer install
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit
```
