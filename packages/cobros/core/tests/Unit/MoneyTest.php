<?php

declare(strict_types=1);

namespace Walter\Cobros\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypeError;
use Walter\Cobros\Money;

final class MoneyTest extends TestCase
{
    public function test_construye_desde_decimal_con_punto(): void
    {
        $money = Money::ofDecimal('150.00');

        $this->assertSame(15000, $money->cents);
        $this->assertSame('BOB', $money->currency);
        $this->assertSame('150.00', $money->toDecimalString());
        $this->assertSame('Bs 150,00', $money->format());
    }

    public function test_acepta_formato_boliviano_con_coma(): void
    {
        $this->assertSame(15000, Money::ofDecimal('150,00')->cents);
        $this->assertSame(123456, Money::ofDecimal('1.234,56')->cents);  // 1234,56 BOB
        $this->assertSame(123456, Money::ofDecimal('1,234.56')->cents);
    }

    public function test_acepta_enteros_como_centavos(): void
    {
        $this->assertSame(500, Money::ofDecimal(5)->cents);
    }

    public function test_formatea_miles_con_punto_y_decimales_con_coma(): void
    {
        $this->assertSame('Bs 1.234,56', Money::formatCents(123456));
        $this->assertSame('Bs 0,01', Money::formatCents(1));
        $this->assertSame('Bs 999.999.999,99', Money::formatCents(99999999999));
        $this->assertSame('-Bs 5,00', Money::formatCents(-500));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function bordes(): iterable
    {
        yield 'un centavo' => ['0.01', 1];
        yield 'maximo del modulo' => ['999999999.99', 99999999999];
        yield 'cero' => ['0', 0];
        yield 'cero con decimales' => ['0.00', 0];
        yield 'sin decimales' => ['12', 1200];
        yield 'un decimal' => ['12,5', 1250];
    }

    #[DataProvider('bordes')]
    public function test_convierte_bordes_sin_perder_centavos(string $value, int $expectedCents): void
    {
        $this->assertSame($expectedCents, Money::ofDecimal($value)->cents);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidos(): iterable
    {
        yield 'texto' => ['abc'];
        yield 'vacio' => [''];
        yield 'tres decimales' => ['1.234'];
        yield 'dos puntos' => ['1.2.3'];
        yield 'solo signo' => ['-'];
    }

    #[DataProvider('invalidos')]
    public function test_rechaza_cadenas_invalidas(string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::ofDecimal($value);
    }

    public function test_rechaza_redondeo_que_cambiaria_el_valor(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::ofDecimal('1.005');
    }

    public function test_rechaza_flotantes_para_no_redondear_en_silencio(): void
    {
        // Un float ya perdió precisión al llegar; redondearlo esconde el error.
        $this->expectException(TypeError::class);

        /** @phpstan-ignore-next-line Intencional: se prueba el rechazo del tipo. */
        Money::ofDecimal(150.005);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function flotantes(): iterable
    {
        yield 'tres decimales' => [150.005];
        yield 'dos decimales exactos' => [150.00];
        yield 'cero' => [0.0];
    }

    #[DataProvider('flotantes')]
    public function test_cualquier_float_es_rechazado_por_firma(float $value): void
    {
        $this->expectException(TypeError::class);

        /** @phpstan-ignore-next-line Intencional: se prueba el rechazo del tipo. */
        Money::ofDecimal($value);
    }

    public function test_las_cadenas_con_tres_decimales_se_rechazan(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::ofDecimal('150.005');
    }

    public function test_rechaza_moneda_invalida(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Money(100, 'BO');
    }

    public function test_operaciones_aritmeticas(): void
    {
        $a = Money::ofDecimal('100.50');
        $b = Money::ofDecimal('50.25');

        $this->assertSame(15075, $a->add($b)->cents);
        $this->assertSame(5025, $a->subtract($b)->cents);
        $this->assertSame(10050, $b->multiply(2)->cents);
        $this->assertTrue($a->greaterThan($b));
        $this->assertTrue($a->equals(Money::ofDecimal('100.50')));
        $this->assertFalse($a->isZero());
        $this->assertTrue(Money::zero()->isZero());
    }

    public function test_no_mezcla_monedas(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::ofDecimal('10.00', 'BOB')->add(Money::ofDecimal('10.00', 'USD'));
    }

    public function test_serializa_para_json(): void
    {
        $this->assertSame(
            '{"cents":15000,"currency":"BOB"}',
            json_encode(Money::ofDecimal('150.00')),
        );
    }
}
