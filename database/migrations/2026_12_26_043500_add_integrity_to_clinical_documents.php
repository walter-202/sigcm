<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clinical_documents', function (Blueprint $table): void {
            $table->string('storage_disk', 64)->nullable();
            $table->char('sha256', 64)->nullable();
            $table->bigInteger('size_bytes')->nullable();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE clinical_documents ADD CONSTRAINT clinical_documents_integrity CHECK (
                (storage_disk IS NULL AND sha256 IS NULL AND size_bytes IS NULL)
                OR (storage_disk IS NOT NULL AND storage_disk IN ('local', 's3')
                    AND sha256 IS NOT NULL AND sha256 ~ '^[a-f0-9]{64}$'
                    AND size_bytes IS NOT NULL AND size_bytes BETWEEN 1 AND 10485760)
            )
        SQL);
    }

    public function down(): void
    {
        Schema::table('clinical_documents', function (Blueprint $table): void {
            $table->dropColumn(['storage_disk', 'sha256', 'size_bytes']);
        });
    }
};
