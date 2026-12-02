{{--
    Agenda médica: leyenda de estados sobre el calendario interactivo.

    La superficie del calendario se incluye desde un partial para que este
    archivo (y con él la leyenda y las reglas de agenda) no dependa del nombre
    de la vista de guava/calendar.
--}}
<div class="sigcm-agenda-calendar">
    <x-filament::section compact>
        <div
            class="sigcm-agenda-legend"
            role="list"
            aria-label="{{ __('sigcm.schedule.legend_title') }}"
        >
            <span class="sigcm-agenda-legend-title">
                {{ __('sigcm.schedule.legend_title') }}
            </span>

            @foreach ($this->getStatusLegend() as $status)
                <span class="sigcm-agenda-legend-item" role="listitem">
                    <span
                        class="sigcm-agenda-legend-swatch"
                        style="background-color: {{ $status['background'] }}; color: {{ $status['text'] }};"
                        aria-hidden="true"
                    ></span>
                    {{ $status['label'] }}
                </span>
            @endforeach
        </div>
    </x-filament::section>

    @include('filament.widgets.partials.calendar-surface')
</div>

<style>
    .sigcm-agenda-calendar {
        display: flex;
        flex-direction: column;
        gap: 1rem;
    }

    .sigcm-agenda-legend {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.5rem 1rem;
        font-size: 0.8125rem;
        color: #374151;
    }

    :is(.dark) .sigcm-agenda-legend {
        color: #e5e7eb;
    }

    .sigcm-agenda-legend-title {
        font-weight: 600;
    }

    .sigcm-agenda-legend-item {
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
    }

    .sigcm-agenda-legend-swatch {
        display: inline-block;
        width: 0.875rem;
        height: 0.875rem;
        border-radius: 0.25rem;
        border: 1px solid rgb(0 0 0 / 0.1);
    }
</style>
