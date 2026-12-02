<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Enums\EpisodeStatus;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

it('los estados de cita implementan etiqueta, color, icono y descripción', function (): void {
    expect(AppointmentStatus::class)->toImplement(
        HasLabel::class,
        HasColor::class,
        HasIcon::class,
        HasDescription::class,
    );

    foreach (AppointmentStatus::cases() as $status) {
        expect($status->getLabel())->not->toBeEmpty()
            ->and($status->getColor())->not->toBeEmpty()
            ->and($status->getIcon())->not->toBeNull()
            ->and($status->getDescription())->not->toBeEmpty();
    }
});

it('los estados de consulta implementan etiqueta, color, icono y descripción', function (): void {
    expect(ConsultationStatus::class)->toImplement(
        HasLabel::class,
        HasColor::class,
        HasIcon::class,
        HasDescription::class,
    );

    foreach (ConsultationStatus::cases() as $status) {
        expect($status->getLabel())->not->toBeEmpty()
            ->and($status->getColor())->not->toBeEmpty()
            ->and($status->getIcon())->not->toBeNull()
            ->and($status->getDescription())->not->toBeEmpty();
    }
});

it('los estados de episodio implementan etiqueta, color, icono y descripción', function (): void {
    expect(EpisodeStatus::class)->toImplement(
        HasLabel::class,
        HasColor::class,
        HasIcon::class,
        HasDescription::class,
    );

    foreach (EpisodeStatus::cases() as $status) {
        expect($status->getLabel())->not->toBeEmpty()
            ->and($status->getColor())->not->toBeEmpty()
            ->and($status->getIcon())->not->toBeNull()
            ->and($status->getDescription())->not->toBeEmpty();
    }
});

it('conserva las etiquetas y los métodos de negocio de las citas', function (): void {
    expect(AppointmentStatus::Pending->getLabel())->toBe('Pendiente')
        ->and(AppointmentStatus::Expired->getLabel())->toBe('Vencida')
        ->and(AppointmentStatus::Pending->isActive())->toBeTrue()
        ->and(AppointmentStatus::Completed->isActive())->toBeFalse()
        ->and(AppointmentStatus::Cancelled->isTerminal())->toBeTrue()
        ->and(AppointmentStatus::schedulableCases())->toBe([AppointmentStatus::Pending, AppointmentStatus::Confirmed])
        ->and(AppointmentStatus::activeValues())->toBe(['pending', 'confirmed', 'checked_in']);
});
