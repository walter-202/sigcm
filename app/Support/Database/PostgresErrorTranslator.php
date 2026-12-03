<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Exceptions\Domain\CitaSolapada;
use App\Exceptions\Domain\CitaSolapadaPaciente;
use App\Exceptions\Domain\DomainException;
use App\Exceptions\Domain\IntegridadDeDatos;
use App\Exceptions\Domain\TransicionNoPermitida;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * Traduce errores de PostgreSQL a excepciones de dominio con mensaje en español.
 *
 * Centraliza lo que antes hacía `SigcmDatabaseService::formatDatabaseException`:
 * extraer el detalle del driver, quitar el prefijo `Error crítico: …` de los
 * procedimientos y reconocer los casos conocidos (solape de agenda, transición
 * de estado inválida). Las Actions de dominio lanzan estas excepciones y las
 * páginas de Filament solo muestran `getMessage()`.
 */
final class PostgresErrorTranslator
{
    /**
     * SQLSTATE de violación de restricción de exclusión (EXCLUDE USING gist).
     */
    private const string SQLSTATE_EXCLUSION_VIOLATION = '23P01';

    /**
     * Convierte cualquier excepción en una excepción de dominio.
     */
    public function translate(Throwable $exception): DomainException
    {
        if ($exception instanceof DomainException) {
            return $exception;
        }

        $detail = $this->detail($exception);
        $sqlState = $this->sqlState($exception);

        // El paciente se evalúa antes que el médico: el trigger del paciente también
        // lanza P0001 con un texto parecido y no debe reportarse como solape de médico.
        if ($this->isPatientOverlap($detail)) {
            return new CitaSolapadaPaciente($exception);
        }

        if ($sqlState === self::SQLSTATE_EXCLUSION_VIOLATION) {
            return new CitaSolapada($exception);
        }

        if ($this->isDoctorOverlap($detail)) {
            return new CitaSolapada($exception);
        }

        if ($this->isInvalidStatusTransition($detail)) {
            return new TransicionNoPermitida($detail, $exception);
        }

        return new IntegridadDeDatos($detail, $exception);
    }

    /**
     * Mensaje legible en español para la UI.
     */
    public function message(Throwable $exception): string
    {
        return $this->translate($exception)->getMessage();
    }

    /**
     * Detalle del error sin el ruido del driver ni el prefijo de los procedimientos.
     */
    public function detail(Throwable $exception): string
    {
        if ($exception instanceof DomainException) {
            return $exception->getMessage();
        }

        $raw = $exception->getMessage();

        if (preg_match('/ERROR:\s*(.+?)(?:\s+DETAIL:|\s+CONTEXT:|\s+\(Connection:|\z)/s', $raw, $matches) === 1) {
            $raw = trim($matches[1]);
        }

        // Los procedimientos envuelven el error: «Error crítico: … Detalle: …».
        if (preg_match('/^Error crítico:\s*(.+?)(?:\s*Detalle:\s*(.+))?$/su', $raw, $matches) === 1) {
            return trim($matches[2] ?? $matches[1]);
        }

        return trim($raw);
    }

    private function sqlState(Throwable $exception): ?string
    {
        if ($exception instanceof QueryException) {
            return $exception->getCode() !== '' ? (string) $exception->getCode() : null;
        }

        $code = $exception->getCode();

        return is_string($code) && $code !== '' ? $code : null;
    }

    private function isDoctorOverlap(string $detail): bool
    {
        $needles = [
            'ya posee una cita activa en ese horario',
            'conflicting key value violates exclusion constraint',
            'ex_doctor_active_appointment_overlap',
        ];

        foreach ($needles as $needle) {
            if (str_contains(mb_strtolower($detail), mb_strtolower($needle))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Solape de paciente: por mensaje del trigger o por nombre del constraint.
     */
    private function isPatientOverlap(string $detail): bool
    {
        if (preg_match('/el paciente id \d+ ya posee una cita activa/iu', $detail) === 1) {
            return true;
        }

        return str_contains(mb_strtolower($detail), 'ex_patient_active_appointment_overlap');
    }

    private function isInvalidStatusTransition(string $detail): bool
    {
        return str_contains(mb_strtolower($detail), 'no es posible pasar la cita');
    }
}
