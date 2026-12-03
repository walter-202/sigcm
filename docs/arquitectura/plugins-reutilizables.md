# Plugins reutilizables: estado y decisiones pendientes (#61)

> Primer corte de **ARQ-09 (#61)**. El issue está bloqueado por decisiones de Walter
> (vendor/namespace, visibilidad, licencia, distribución), así que este documento deja el
> estado real y las opciones para decidir. **No** crea repos, workflows, path repositories
> ni cambia `Dockerfile`/`composer.*`.

## 1. Estado real hoy

| Elemento | Estado |
|---|---|
| Monorepo local | `booking-slots/` con tres paquetes: `booking-slots/core`, `booking-slots/filament` y `booking-slots/filament-kit`. |
| Namespaces | `BookingSlots\*` (antes `walter-plugins` y `Walter202\Scheduling`, ambos provisionales). |
| Remoto | `walter-202/booking-slots` **no existe todavía**: nada publicado ni etiquetado. |
| Consumo desde sigcm | aún no hay `path repository` en `composer.json` de este repo; la distribución sigue pendiente. |
| Pruebas del core | PHP puro, sin framework; cobertura con PHPUnit y PHPStan en nivel máximo. |
| Pruebas del plugin | Plugin de Filament ^5.12.1 sobre Testbench, probado contra Laravel 12 y 13. |

Lo que ya está resuelto en local es el **diseño de los paquetes** (núcleo sin dependencias de
Laravel, plugin que lo expone en Filament). Lo que falta es la **distribución**: repositorio,
etiqueta, canal de instalación y CI.

## 2. Decisiones pendientes de Walter

La guía §12.6 del repositorio de plugins resume estas decisiones; aquí se repiten con la
recomendación del equipo. Ninguna se puede tomar por el agente.

| # | Decisión | Opciones | Recomendación | Impacto si se retrasa |
|---|---|---|---|---|
| 1 | **Vendor / organización** | `walter-202` personal · organización de equipo · otro vendor | Organización del equipo, con vendor corto (p. ej. `sigcm`) para que el nombre del paquete no dependa de una persona. | El namespace `BookingSlots\*` queda provisional y renombrarlo después es un breaking change. |
| 2 | **Visibilidad** | Público (Packagist) · privado (VCS o registro privado) | Privado mientras el producto no sea open source. | Cambiar de público a privado después obliga a reescribir todos los `composer.json` consumidores. |
| 3 | **Licencia** | MIT · propietaria · otra | Si es privado, licencia propietaria explícita en `LICENSE.md`. | Sin licencia, Composer y las auditorías legales no saben qué permite el paquete. |
| 4 | **Estrategia de repos** | Monorepo + split · repos separados desde el inicio | Monorepo + split por etiqueta: un solo PR para cambios que tocan core y plugin a la vez. | Repos separados desde el inicio duplican el trabajo de sincronizar versiones. |
| 5 | **Canal privado** | VCS (GitHub privado) · Private Packagist · Satis | VCS primero (coste cero); Private Packagist solo si aparecen varios paquetes o equipos. | Sin canal definido, sigcm no puede dejar el `path repository`. |
| 6 | **Piso de versiones** | PHP 8.3 · 8.3–8.4 · Laravel 12/13 | Soportar PHP 8.3 y 8.4, Laravel 12 y 13, Filament `^5.12.1`. | Fijar un piso más alto deja fuera a clinic/omnia/exam-system si corren versiones distintas. |
| 7 | **Migraciones genéricas** | Publicar migraciones del paquete · dejar el esquema a la app | Publicar migraciones con nombres genéricos y `published_at` para que cada app las pueda personalizar. | Si las migraciones quedan en la app, el paquete no es realmente instalable. |

## 3. Matriz de CI propuesta

Un job por paquete, y Pint/PHPStan en un job aparte para no multiplicarlos por la matriz.

**Core (`booking-slots/core`)**

| PHP | Dependencias | Comando |
|---|---|---|
| 8.3 | `--prefer-lowest` | `composer update --prefer-lowest && vendor/bin/phpunit` |
| 8.3 | estable | `composer update && vendor/bin/phpunit` |
| 8.4 | `--prefer-lowest` | `composer update --prefer-lowest && vendor/bin/phpunit` |
| 8.4 | estable | `composer update && vendor/bin/phpunit` |

**Plugin (`booking-slots/filament`, Filament `^5.12.1`)**

| PHP | Laravel | Dependencias |
|---|---|---|
| 8.3 | 12 (Testbench 10) | `--prefer-lowest` y estable |
| 8.3 | 13 (Testbench 11) | `--prefer-lowest` y estable |
| 8.4 | 12 (Testbench 10) | `--prefer-lowest` y estable |
| 8.4 | 13 (Testbench 11) | `--prefer-lowest` y estable |

**Estilo y estática (job aparte)**

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/phpstan analyse --memory-limit=1G -c phpstan-strict.neon   # nivel máx. del core
```

**Split del monorepo**

Si se elige monorepo + split, el workflow de etiqueta usa
`danharrin/monorepo-split-github-action` para publicar cada carpeta como repo de solo lectura.
El split se dispara al crear la etiqueta `vX.Y.Z`, no en cada push.

## 4. Plan de migración de sigcm

1. **Publicar la primera etiqueta** `v0.1.0` de los paquetes en el canal decidido, con
   `CHANGELOG.md` (Keep a Changelog) y `LICENSE.md`.
2. **Sustituir el path repository** por VCS/Packagist en `composer.json` de sigcm:
   `"walter-202/scheduling-core": "^0.1"` (nombre definitivo según la decisión 1) y fijar
   `composer.lock`.
3. **Docker sin `../walter-plugins`**: la imagen debe construir solo con el repo, sin copiar
   carpetas hermanas; por eso el paso anterior es requisito.
4. **Credenciales del canal privado**: token de solo lectura como `COMPOSER_AUTH` en los
   secretos de CI, nunca en el repo ni en la imagen.
5. **Desarrollo local**: `path repository` con `"symlink": true` únicamente en el entorno de
   desarrollo, nunca en CI ni en producción.

## 5. Checklist de criterios de aceptación (#61)

| Criterio | Estado |
|---|---|
| Repo(s) creados según la decisión; si es monorepo, workflow de split al etiquetar | ⛔ Bloqueado (decisión 4 y repo remoto inexistente) |
| Vendor y namespace definitivos antes de la primera etiqueta | ⛔ Bloqueado (decisión 1) |
| CI por paquete (core y plugin con las matrices de arriba) | 📐 Propuesto en §3, sin implementar |
| `CHANGELOG.md`, SemVer y etiqueta `v0.1.0`; `LICENSE.md` según la decisión | ⛔ Bloqueado (decisión 3) |
| Canal de instalación funcionando: sigcm con VCS/Packagist y Docker sin `../walter-plugins` | ⛔ Bloqueado (decisión 5) |
| Token de solo lectura como secreto de CI si el canal es privado | 📐 Propuesto en §4.4 |
| Desarrollo local documentado (path repository con `symlink: true` solo en local) | 📐 Documentado en §4.5 |
| README por paquete con instalación, registro del plugin y adaptadores | ⛔ Pendiente de la primera publicación |

Leyenda: ⛔ bloqueado por una decisión de Walter · 📐 propuesto, listo para implementar ·
✅ hecho (ninguno todavía en remoto).

## 6. Qué NO hace este documento

- No crea repositorios ni organizaciones.
- No añade workflows de GitHub Actions al monorepo.
- No modifica `composer.json`, `composer.lock`, `Dockerfile`, `docker/**` ni la CI de sigcm.
- No define el nombre definitivo del vendor: eso es la decisión 1.

Cuando Walter resuelva las decisiones 1–5, la implementación es un issue nuevo con el plan de
§3 y §4 como punto de partida.
