# walter-202/voice-form-fill

Motor agnóstico de **dictado por voz a borrador revisable de formularios** para Laravel 13 (compatible con Filament, Livewire o APIs, sin acoplarse a un SDK concreto de IA).

## Principios de seguridad

- **Nunca auto-guarda:** toda propuesta devuelve `reviewRequired = true` y un mapa `values()` para hidratar el formulario y exigir revisión humana antes de guardar.
- **Sanitización estricta (`ProposalSanitizer`):** descarta campos no declarados, campos `fillable = false`, valores fuera de enum/tipo/rango, confianza insuficiente y campos con `requireTranscriptEvidence = true` que no aparezcan en el dictado.
- **Agnóstico al proveedor IA:** basta implementar el contrato `LanguageModel` (o pasar un closure en `CallableLanguageModel`).

## Verificación

```bash
composer install
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpunit
```
