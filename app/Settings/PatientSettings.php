<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Reglas de registro de pacientes (#35).
 */
class PatientSettings extends Settings
{
    /**
     * Tipos de documento aceptados en el alta de pacientes.
     *
     * @var list<string>
     */
    public array $document_types = ['CI', 'PASAPORTE'];

    /**
     * Exigir documento para dar de alta a un paciente.
     */
    public bool $require_document = false;

    /** @var list<string> */
    public array $consent_required_order_types = [];

    public static function group(): string
    {
        return 'patients';
    }
}
