{{--
    Agenda médica: leyenda de estados sobre el calendario interactivo.

    La superficie del calendario se incluye desde un partial para que este
    archivo (y con él la leyenda y las reglas de agenda) no dependa del nombre
    de la vista de guava/calendar.

    En pantallas angostas (< 640 px) la semana no cabe: el calendario abre en
    vista de día, la barra de FullCalendar se apila y oculta "Mes"/"Semana"
    (siguen accesibles en escritorio). Todo es presentación: los eventos, las
    reservas y el menú de acciones no cambian.
--}}
<div
    class="sigcm-agenda-calendar"
    x-data="sigcmAgendaResponsive({
        mobileBreakpoint: 640,
        defaultView: @js($this->getCalendarView()->value),
    })"
>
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
        min-width: 0;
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

    /* Pantallas angostas: barra apilada, sin desbordes y sin vistas que no caben. */
    @media (max-width: 639.98px) {
        .sigcm-agenda-calendar .ec-toolbar {
            flex-direction: column;
            align-items: stretch;
            gap: 0.5rem;
            margin-block-end: 0.75rem;
        }

        .sigcm-agenda-calendar .ec-toolbar > * {
            justify-content: center;
            flex-wrap: wrap;
            column-gap: 0.5rem;
            row-gap: 0.5rem;
        }

        /* Título arriba; navegación y vistas en una segunda fila centrada. */
        .sigcm-agenda-calendar .ec-toolbar .ec-start,
        .sigcm-agenda-calendar .ec-toolbar .ec-center {
            flex-basis: 100%;
        }

        .sigcm-agenda-calendar .ec-toolbar .ec-end {
            width: 100%;
            justify-content: space-between;
        }

        .sigcm-agenda-calendar .ec-toolbar .ec-title {
            text-align: center;
            font-size: 1rem;
            line-height: 1.5rem;
        }

        /* "Mes" y "Semana" no caben: quedan como vistas de escritorio. */
        .sigcm-agenda-calendar .ec-toolbar .ec-dayGridMonth,
        .sigcm-agenda-calendar .ec-toolbar .ec-timeGridWeek {
            display: none;
        }

        .sigcm-agenda-calendar .ec-toolbar .ec-button {
            min-height: 2.5rem;
            padding: 0.5rem 0.75rem;
            font-size: 0.875rem;
            line-height: 1.25rem;
        }

        .sigcm-agenda-calendar .ec-toolbar .ec-button-group .ec-button {
            padding: 0.5rem 0.75rem;
        }

        .sigcm-agenda-calendar .ec-toolbar .ec-prev,
        .sigcm-agenda-calendar .ec-toolbar .ec-next {
            min-width: 2.75rem;
        }

        /* Menú de acciones: nunca fuera de la pantalla. */
        .sigcm-agenda-calendar [calendar-context-menu] [x-bind='menu'] {
            max-width: calc(100vw - 1.5rem);
            max-height: min(70vh, 26rem);
            overflow-y: auto;
        }

        .sigcm-agenda-calendar .ec-event {
            /* El título del evento no debe empujar el ancho de la rejilla. */
            min-width: 0;
        }
    }

</style>

<script>
    document.addEventListener('alpine:init', () => {
        Alpine.data('sigcmAgendaResponsive', (config) => ({
            mobileBreakpoint: config.mobileBreakpoint ?? 640,
            defaultView: config.defaultView ?? 'timeGridWeek',
            compact: false,

            init() {
                this.compact = this.isCompact()

                if (this.compact) {
                    this.$nextTick(() => this.applyInitialView())
                }
            },

            isCompact() {
                return window.matchMedia(`(max-width: ${this.mobileBreakpoint - 0.02}px)`).matches
            },

            /**
             * La vista inicial de móvil se aplica cuando el calendario de guava ya está
             * montado (componente Alpine aparte); si aún no existe, se reintenta brevemente.
             */
            applyInitialView(attempt = 0) {
                if (this.setCalendarView('timeGridDay')) {
                    return
                }

                if (attempt < 20) {
                    setTimeout(() => this.applyInitialView(attempt + 1), 50)
                }
            },

            setCalendarView(view) {
                const widget = this.$el.querySelector('[data-calendar-widget]')
                const calendar = widget?._x_dataStack?.[0] ?? null

                if (!widget || !calendar?.$wire?.setOption) {
                    return false
                }

                calendar.$wire.setOption('view', view)

                return true
            },
        }))
    })
</script>
