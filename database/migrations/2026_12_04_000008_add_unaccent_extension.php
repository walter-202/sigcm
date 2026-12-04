<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Búsqueda de pacientes sin acentos (F8, P0-A).
 *
 * `unaccent` es una extensión de PostgreSQL 17: convierte «Suárez» y «suarez»
 * en la misma cadena. La búsqueda de Cobros la usa con `unaccent(...) ILIKE`,
 * así que no hace falta duplicar columnas normalizadas ni depender de un
 * índice funcional: el volumen de cobros por sede es pequeño.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
    }

    public function down(): void
    {
        // La extensión puede estar en uso por otras consultas: no se elimina.
    }
};
