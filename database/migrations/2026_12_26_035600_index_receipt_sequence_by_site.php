<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX cobros_payments_site_receipt_sequence
            ON cobros_payments (site_id, (substring(receipt_number from '^REC-[0-9]+-([0-9]+)$')::numeric) DESC NULLS LAST)
            WHERE receipt_number IS NOT NULL
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX cobros_payments_site_receipt_sequence');
    }
};
