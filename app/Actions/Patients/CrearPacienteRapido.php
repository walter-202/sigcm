<?php

declare(strict_types=1);

namespace App\Actions\Patients;

use App\Enums\DocumentType;
use App\Models\Patient;
use App\Queries\PacienteDuplicadoQuery;
use App\Support\Patients\PatientContactRules;
use Illuminate\Validation\ValidationException;

/**
 * Alta rápida de paciente desde la reserva de cita (#20).
 */
final class CrearPacienteRapido
{
    public function __construct(
        private readonly PacienteDuplicadoQuery $duplicados,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data): Patient
    {
        $normalized = PatientContactRules::normalizeFormData($data);

        $documentType = $normalized['document_type'] ?? null;
        $documentTypeValue = $documentType instanceof DocumentType
            ? $documentType->value
            : (is_string($documentType) ? $documentType : null);
        $documentNumber = isset($normalized['document_number']) && is_string($normalized['document_number'])
            ? $normalized['document_number']
            : null;

        $existing = $this->duplicados->findByDocument($documentTypeValue, $documentNumber);

        if ($existing instanceof Patient) {
            throw ValidationException::withMessages([
                'document_number' => __('sigcm.patients.duplicates.document_exists', [
                    'name' => $existing->full_name,
                ]),
            ]);
        }

        return Patient::query()->create([
            'document_type' => $documentTypeValue,
            'document_number' => $documentNumber,
            'first_names' => trim((string) ($normalized['first_names'] ?? '')),
            'last_names' => trim((string) ($normalized['last_names'] ?? '')),
            'phone' => $normalized['phone'] ?? null,
            'birth_date' => filled($normalized['birth_date'] ?? null) ? $normalized['birth_date'] : null,
            'is_active' => true,
        ]);
    }
}
