<?php

declare(strict_types=1);

namespace Tests\Feature\Cobros;

use App\Actions\Appointments\CancelarCita;
use App\Actions\Cobros\AnularCobroDeCita;
use App\Actions\Cobros\RegistrarPagoManual;
use App\Actions\Cobros\SincronizarCobroDeCita;
use App\Actions\Cobros\VerificarPago;
use App\Enums\AppointmentStatus;
use App\Filament\Resources\Charges\Pages\ViewCharge;
use App\Models\Appointment;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\Site;
use App\Models\User;
use App\Notifications\Cobros\PaymentVerificationResultNotification;
use App\Support\Sites\CurrentSite;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;
use Walter\Cobros\Enums\ChargeState;
use Walter\Cobros\Enums\PaymentMethod;
use Walter\Cobros\Enums\PaymentStatus;
use Walter\Cobros\Models\Charge;
use Walter\Cobros\Models\Payment;
use Walter\Cobros\Money;

final class ConciliacionManualTest extends TestCase
{
    /**
     * @param  callable(Charge, Appointment, User, User): void  $test
     */
    private function conCobroDeCienBolivianos(callable $test): void
    {
        config(['database.default' => 'pgsql']);
        DB::purge('pgsql');
        Http::preventStrayRequests();
        Filament::setCurrentPanel('admin');
        $this->travelTo(now()->setDate(2030, 1, 7)->setTime(9, 0));
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();

        try {
            $site = Site::query()->orderBy('id')->firstOrFail();
            $recepcion = User::query()->where('email', 'recepcion@sigcm.local')->firstOrFail();
            $admin = User::query()->where('email', 'admin@sigcm.local')->firstOrFail();
            $recepcion->sites()->sync([$site->id]);
            $this->actingAs($recepcion);
            app(CurrentSite::class)->set($site->id);

            $service = Service::factory()->create();
            ServicePrice::factory()->for($service)->price('100.00')->create(['site_id' => $site->id]);
            $appointment = Appointment::factory()->create([
                'site_id' => $site->id,
                'service_id' => $service->id,
                'starts_at' => now()->addDay(),
                'ends_at' => now()->addDay()->addMinutes(30),
                'status' => AppointmentStatus::Pending,
            ]);
            $charge = app(SincronizarCobroDeCita::class)->execute($appointment);
            $this->assertInstanceOf(Charge::class, $charge);
            $test($charge, $appointment, $recepcion, $admin);
        } finally {
            $connection->rollBack();
            app(CurrentSite::class)->set(null);
            $this->travelBack();
        }
    }

    private function transferencia(Charge $charge, string $amount, string $reference): Payment
    {
        return app(RegistrarPagoManual::class)->execute(
            charge: $charge,
            amount: Money::ofDecimal($amount),
            method: PaymentMethod::Transfer,
            reference: $reference,
            receiptPath: 'comprobantes/'.$reference.'.pdf',
        );
    }

    public function test_las_aprobaciones_bloquean_primero_el_cobro_compartido_y_recalculan_el_saldo(): void
    {
        $this->conCobroDeCienBolivianos(function (Charge $charge, Appointment $appointment, User $recepcion, User $admin): void {
            $first = $this->transferencia($charge, '50.00', 'QA-PARCIAL-A');
            $second = $this->transferencia($charge, '50.00', 'QA-PARCIAL-B');
            $second->load('charge');
            $this->actingAs($admin);
            $locks = [];
            DB::listen(static function (QueryExecuted $event) use (&$locks): void {
                if (str_contains($event->sql, 'for update') && preg_match('/from "(cobros_charges|cobros_payments)"/', $event->sql, $match)) {
                    $locks[] = $match[1];
                }
            });

            foreach ([$first, $second] as $payment) {
                $locks = [];
                app(VerificarPago::class)->approve($payment, $admin->id);
                $this->assertSame(['cobros_charges', 'cobros_payments'], array_slice($locks, 0, 2));
            }

            $this->assertSame(ChargeState::Paid, $charge->refresh()->status);
            $this->assertSame(0, $charge->balance()->cents);
            $this->assertSame(5000, (int) $first->refresh()->balance_after_cents);
            $this->assertSame(0, (int) $second->refresh()->balance_after_cents);
            $this->assertNotSame($first->receipt_number, $second->receipt_number);
        });
    }

    public function test_el_recibo_congela_el_saldo_en_orden_de_aprobacion_aunque_coincida_el_segundo(): void
    {
        $this->conCobroDeCienBolivianos(function (Charge $charge, Appointment $appointment, User $recepcion, User $admin): void {
            $older = $this->transferencia($charge, '40.00', 'QA-ANTERIOR');
            $newer = $this->transferencia($charge, '60.00', 'QA-POSTERIOR');
            $this->actingAs($admin);

            $verifier = app(VerificarPago::class);
            $verifier->approve($newer, $admin->id);
            $verifier->approve($older, $admin->id);

            $this->assertSame(0, $charge->refresh()->balance()->cents);
            $this->assertSame(4000, $newer->refresh()->getAttribute('balance_after_cents'));
            $this->assertSame(0, $older->refresh()->getAttribute('balance_after_cents'));
        });
    }

    public function test_el_excedente_en_revision_no_emite_recibo_ni_se_anuncia_como_verificado(): void
    {
        $this->conCobroDeCienBolivianos(function (Charge $charge, Appointment $appointment, User $recepcion, User $admin): void {
            $first = $this->transferencia($charge, '60.00', 'QA-PRIMERO');
            $extra = $this->transferencia($charge, '50.00', 'QA-EXCEDENTE');
            $this->actingAs($admin);
            app(VerificarPago::class)->approve($first, $admin->id);
            $resultados = $recepcion->notifications()->where('type', PaymentVerificationResultNotification::class);
            $anteriores = $resultados->pluck('id');

            $page = Livewire::test(ViewCharge::class, ['record' => $charge->getRouteKey()])
                ->callAction('verificarPago', data: ['payment_id' => $extra->id])
                ->assertHasNoActionErrors();

            $this->assertSame(PaymentStatus::RequiresReview, $extra->refresh()->status);
            $this->assertNull($extra->receipt_number);
            $this->assertSame(4000, $charge->refresh()->balance()->cents);
            $this->assertSame(ChargeState::Open, $charge->status);
            $this->assertNotNull($first->refresh()->receipt_number);
            $nuevos = $resultados->whereNotIn('id', $anteriores)->get();
            $this->assertNotContains(__('caja.notifications.verified_title'), $nuevos->pluck('data.title'));
            $this->assertCount(1, $nuevos);
            $this->assertSame(__('caja.notifications.review_title'), $nuevos->sole()->data['title']);
            $this->assertSame(__('caja.notifications.review_body'), $nuevos->sole()->data['body']);
            $page->assertNotified(Notification::make()->title(__('caja.messages.payment_requires_review'))->warning());
        });
    }

    public function test_rechazar_impide_una_aprobacion_tardia_y_conserva_el_motivo(): void
    {
        $this->conCobroDeCienBolivianos(function (Charge $charge, Appointment $appointment, User $recepcion, User $admin): void {
            $payment = $this->transferencia($charge, '100.00', 'QA-RECHAZO');
            $this->actingAs($admin);
            $verificador = app(VerificarPago::class);
            $verificador->reject($payment, 'Comprobante sin coincidencia', $admin->id);

            try {
                $verificador->approve($payment, $admin->id);
                $this->fail('Una aprobación tardía no puede reemplazar el rechazo.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame(__('caja.errors.payment_not_pending'), $exception->getMessage());
            }

            $this->assertSame(PaymentStatus::Rejected, $payment->refresh()->status);
            $this->assertSame('Comprobante sin coincidencia', $payment->rejection_reason);
            $this->assertSame($admin->id, $payment->verified_by);
            $this->assertNull($payment->receipt_number);
            $this->assertSame(10000, $charge->refresh()->balance()->cents);
        });
    }

    public function test_reintentar_la_anulacion_con_transferencia_pendiente_solo_reserva_la_devolucion_del_abono(): void
    {
        $this->conCobroDeCienBolivianos(function (Charge $charge, Appointment $appointment, User $recepcion, User $admin): void {
            $abono = $this->transferencia($charge, '40.00', 'QA-ABONO');
            $pendiente = $this->transferencia($charge, '60.00', 'QA-PENDIENTE');
            $this->actingAs($admin);
            $numero = app(VerificarPago::class)->approve($abono, $admin->id)->receipt_number;
            $this->assertNotNull($numero);

            app(CancelarCita::class)->handle($appointment, $admin->id, 'Cambio de horario');
            $anulacion = $charge->refresh()->getRawOriginal('refund_pending_at');
            $this->assertNotNull($anulacion);
            $this->travel(5)->minutes();
            app(AnularCobroDeCita::class)->execute($appointment, 'Reintento');

            $this->assertSame(ChargeState::Voided, $charge->refresh()->status);
            $this->assertSame(4000, (int) $charge->getAttribute('refund_pending_cents'));
            $this->assertSame($anulacion, $charge->getRawOriginal('refund_pending_at'));
            $this->assertSame('Cambio de horario', $charge->getAttribute('void_reason'));
            $this->assertSame(2, $charge->payments()->count());
            $this->assertSame(PaymentStatus::Completed, $abono->refresh()->status);
            $this->assertSame($numero, $abono->receipt_number);
            $this->assertSame(PaymentStatus::Rejected, $pendiente->refresh()->status);
            $this->assertSame(__('caja.errors.charge_voided_system_reason'), $pendiente->rejection_reason);
            $this->assertNull($pendiente->receipt_number);
        });
    }
}
