<?php

declare(strict_types=1);

namespace BookingSlots\Filament\Tests\Fixtures;

use BookingSlots\Filament\Forms\Components\SlotPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * Formulario mínimo para probar el campo como lo usaría una app.
 */
class SlotPickerForm extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public array $data = [
        'doctor_id' => 7,
    ];

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('doctor_id')
                    ->numeric(),
                DatePicker::make('date'),
                SlotPicker::make('starts_at')
                    ->resource(static function (Get $get): int|string|null {
                        $value = $get('doctor_id');

                        return is_numeric($value) ? (int) $value : null;
                    })
                    ->dateField('date'),
            ])
            ->statePath('data');
    }

    public function render(): View
    {
        /** @var view-string $view */
        $view = 'slot-picker-form';

        return view($view);
    }

    /** Guarda como lo haría una acción de Filament: valida el schema completo. */
    public function save(): void
    {
        $this->data = $this->getSchema('form')?->getState() ?? [];
    }
}
