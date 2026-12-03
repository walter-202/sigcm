<?php

declare(strict_types=1);

use App\Exceptions\Domain\CitaSolapada;
use App\Exceptions\Domain\CitaSolapadaPaciente;
use App\Exceptions\Domain\IntegridadDeDatos;
use App\Exceptions\Domain\TransicionNoPermitida;
use App\Services\SigcmDatabaseService;
use App\Support\Database\PostgresErrorTranslator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('traduce la violación de exclusión 23P01 a CitaSolapada', function (): void {
    $translator = new PostgresErrorTranslator;
    $exception = new QueryException(
        'pgsql',
        'insert into appointments ...',
        [],
        new PDOException('SQLSTATE[23P01]: Exclusion violation: 7 ERROR: conflicting key value violates exclusion constraint "ex_doctor_active_appointment_overlap"'),
    );

    $translated = $translator->translate($exception);

    expect($translated)->toBeInstanceOf(CitaSolapada::class)
        ->and($translated->reason())->toBe('cita_solapada')
        ->and($translated->getMessage())->toContain('cita activa en ese horario');
});

it('traduce un P0001 de transición de estado a TransicionNoPermitida', function (): void {
    $translator = new PostgresErrorTranslator;

    $exception = new QueryException(
        'pgsql',
        'update appointments ...',
        [],
        new PDOException("SQLSTATE[P0001]: Raise exception: 7 ERROR: No es posible pasar la cita #12 desde 'Completada' hacia 'Confirmada'."),
    );

    $translated = $translator->translate($exception);

    expect($translated)->toBeInstanceOf(TransicionNoPermitida::class)
        ->and($translated->reason())->toBe('transicion_no_permitida')
        ->and($translated->getMessage())->toContain('No es posible pasar la cita');
});

it('traduce el solape lanzado por el trigger a CitaSolapada', function (): void {
    $translator = new PostgresErrorTranslator;

    $exception = new QueryException(
        'pgsql',
        'insert ...',
        [],
        new PDOException('SQLSTATE[P0001]: Raise exception: 7 ERROR: Error de integridad en agenda: el médico ID 3 ya posee una cita activa en ese horario.'),
    );

    expect($translator->translate($exception))->toBeInstanceOf(CitaSolapada::class);
});

it('traduce el solape de paciente del trigger a CitaSolapadaPaciente', function (): void {
    $translator = new PostgresErrorTranslator;

    // Cadena real de fn_validar_solapamiento_paciente.
    $exception = new QueryException(
        'pgsql',
        'insert into appointments ...',
        [],
        new PDOException('SQLSTATE[P0001]: Raise exception: 7 ERROR: Error de integridad en agenda: el paciente ID 6 ya posee una cita activa en ese horario.'),
    );

    $translated = $translator->translate($exception);

    expect($translated)->toBeInstanceOf(CitaSolapadaPaciente::class)
        ->and($translated->reason())->toBe('cita_solapada_paciente')
        ->and($translated->getMessage())->toBe('El paciente ya tiene otra cita activa en ese horario.');
});

it('distingue el solape de médico del de paciente con las cadenas reales del trigger', function (string $mensaje, string $clase): void {
    $translator = new PostgresErrorTranslator;

    $exception = new QueryException(
        'pgsql',
        'insert ...',
        [],
        new PDOException("SQLSTATE[P0001]: Raise exception: 7 ERROR: {$mensaje}"),
    );

    expect($translator->translate($exception))->toBeInstanceOf($clase);
})->with([
    'médico' => [
        'Error de integridad en agenda: el médico ID 3 ya posee una cita activa en ese horario.',
        CitaSolapada::class,
    ],
    'paciente' => [
        'Error de integridad en agenda: el paciente ID 6 ya posee una cita activa en ese horario.',
        CitaSolapadaPaciente::class,
    ],
]);

it('reconoce el solape de paciente por el nombre del constraint', function (): void {
    $translator = new PostgresErrorTranslator;

    $exception = new QueryException(
        'pgsql',
        'insert ...',
        [],
        new PDOException('SQLSTATE[23P01]: Exclusion violation: 7 ERROR: conflicting key value violates exclusion constraint "ex_patient_active_appointment_overlap"'),
    );

    expect($translator->translate($exception))->toBeInstanceOf(CitaSolapadaPaciente::class);
});

it('cae en IntegridadDeDatos para errores desconocidos', function (): void {
    $translator = new PostgresErrorTranslator;

    $exception = new QueryException(
        'pgsql',
        'insert ...',
        [],
        new PDOException('SQLSTATE[23514]: Check violation: 7 ERROR: new row violates check constraint "ck_appointment_status"'),
    );

    $translated = $translator->translate($exception);

    expect($translated)->toBeInstanceOf(IntegridadDeDatos::class)
        ->and($translated->reason())->toBe('integridad_de_datos')
        ->and($translated->getMessage())->toContain('ck_appointment_status');
});

it('devuelve la misma excepción de dominio sin envolverla otra vez', function (): void {
    $translator = new PostgresErrorTranslator;
    $original = new CitaSolapada;

    expect($translator->translate($original))->toBe($original);
});

it('extrae el detalle sin el prefijo de los procedimientos', function (): void {
    $translator = new PostgresErrorTranslator;

    $message = $translator->detail(new RuntimeException(
        'SQLSTATE[P0001]: Raise exception: 7 ERROR: Error crítico: reprogramación revertida. Detalle: El nuevo horario debe ser distinto al horario anterior.'
    ));

    expect($message)->toBe('El nuevo horario debe ser distinto al horario anterior.');
});

it('el envoltorio @deprecated del servicio delega en el traductor', function (): void {
    $service = app(SigcmDatabaseService::class);

    $message = $service->formatDatabaseException(new RuntimeException(
        'SQLSTATE[23P01]: Exclusion violation: 7 ERROR: conflicting key value violates exclusion constraint "ex_doctor_active_appointment_overlap"'
    ));

    expect($message)->toContain('cita activa en ese horario');
});

it('traduce un solape real de PostgreSQL de extremo a extremo', function (): void {
    $connection = DB::connection('pgsql');
    $connection->beginTransaction();

    try {
        $existing = $connection->table('appointments')->whereIn('status', ['pending', 'confirmed', 'checked_in'])->first();

        if ($existing === null) {
            $this->markTestSkipped('La base de pruebas no tiene citas activas sembradas.');
        }

        try {
            $connection->transaction(function () use ($connection, $existing): void {
                $connection->table('appointments')->insert([
                    'patient_id' => 9,
                    'doctor_id' => $existing->doctor_id,
                    'created_by_user_id' => 1,
                    'starts_at' => $existing->starts_at,
                    'ends_at' => $existing->ends_at,
                    'status' => 'confirmed',
                    'reason' => 'Solape para el traductor',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

            $this->fail('La base debía rechazar el solape.');
        } catch (QueryException $exception) {
            expect(app(PostgresErrorTranslator::class)->translate($exception))
                ->toBeInstanceOf(CitaSolapada::class);
        }
    } finally {
        $connection->rollBack();
    }
});
