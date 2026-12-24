#!/usr/bin/env bash
# Usar el Laravel y Filament fijados en composer.lock de SIGCM.
set -euo pipefail
cd "$(dirname "$0")/.."
export APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: QUEUE_CONNECTION=sync MAIL_MAILER=array

packages=(
    packages/booking-slots/core
    packages/ai/{voice-form-fill,voice-form-fill-filament}
    packages/cobros/{siat,siat-filament}
    packages/inventory/{core,filament}
    packages/notifications/{whatsapp,whatsapp-filament}
    packages/scheduling/{waitlist,waitlist-filament}
)

vendor/bin/phpstan analyse --level=6 --no-progress "${packages[@]/%//src}"

# Cada Testbench arranca su propia aplicación, sin reutilizar paneles ni eventos.
for package in "${packages[@]}"; do
    echo "PHPUnit $package"
    vendor/bin/phpunit --configuration "$package/phpunit.xml" --bootstrap vendor/autoload.php \
        --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete
done

# Booking Slots usa Pest con su propio TestCase de Testbench.
plugin=packages/booking-slots/filament
vendor/bin/phpstan analyse --level=8 --no-progress "$plugin/src"
DB_CONNECTION=testing vendor/bin/pest --configuration "$plugin/phpunit.xml" \
    --test-directory="$plugin/tests" --bootstrap vendor/autoload.php \
    --fail-on-empty-test-suite --fail-on-skipped --fail-on-incomplete
