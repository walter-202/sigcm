<?php

use Tests\TestCase;

// Pest convive con las 43 pruebas PHPUnit existentes.
pest()->extend(TestCase::class)->in('Feature', 'Filament', 'Arch');
