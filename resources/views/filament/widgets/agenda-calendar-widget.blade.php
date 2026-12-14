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
    x-on:click.capture="rememberMenuOrigin($event)"
    x-on:click.window.capture="dismissMenuOutside($event)"
    x-on:focusin="describeMenuTrigger($event.target)"
    x-on:keydown.capture="handleMenuKey($event)"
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
                <span
                    class="sigcm-agenda-legend-pill"
                    role="listitem"
                    style="background-color: {{ $status['background'] }}; color: {{ $status['text'] }}; border-color: {{ $status['text'] }}33;"
                >
                    <span
                        class="sigcm-agenda-legend-dot"
                        style="background-color: {{ $status['text'] }};"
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
        gap: 0.375rem 0.625rem;
        font-size: 0.8125rem;
        color: #374151;
    }

    :is(.dark) .sigcm-agenda-legend {
        color: #e5e7eb;
    }

    .sigcm-agenda-legend-title {
        font-weight: 600;
    }

    .sigcm-agenda-legend-pill {
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
        padding: 0.25rem 0.625rem;
        border-radius: 9999px;
        border: 1px solid transparent;
        font-size: 0.75rem;
        font-weight: 600;
        line-height: 1.2;
    }

    .sigcm-agenda-legend-dot {
        display: inline-block;
        width: 0.5rem;
        height: 0.5rem;
        border-radius: 9999px;
    }

    .sigcm-agenda-calendar [calendar-context-menu] [popover] {
        position: fixed !important;
        inset: var(--agenda-menu-y, 8px) auto auto var(--agenda-menu-x, 8px) !important;
        margin: 0;
        max-width: min(20rem, calc(100vw - 16px));
        max-height: min(26rem, calc(100dvh - 16px));
        overflow: auto;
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
            menuTrigger: null,
            menuOrigin: null,
            menuPanel: null,
            menuObserver: null,

            init() {
                this.compact = this.isCompact()

                // Guava loads its actions asynchronously and shows the panel with Alpine's x-show.
                const panel = this.$el.querySelector('[calendar-context-menu] [x-bind="menu"]')
                if (panel) {
                    this.menuPanel = panel
                    panel.setAttribute('popover', 'manual')
                    panel.setAttribute('role', 'menu')
                    this.menuObserver = new MutationObserver(() => this.syncMenu())
                    this.menuObserver.observe(panel, {
                        attributes: true, attributeFilter: ['style'], childList: true, subtree: true,
                    })
                    // A quick reopen can cancel x-show's leave transition without changing display.
                    this.menuObserver.observe(panel.closest('[data-calendar-widget]'), {
                        attributes: true, attributeFilter: ['class'], subtree: true,
                    })
                }

                if (this.compact) {
                    this.$nextTick(() => this.applyInitialView())
                }
            },

            destroy() {
                this.menuObserver?.disconnect()
            },

            describeMenuTrigger(target) {
                const trigger = target.closest('.ec-event[role="button"]')
                if (trigger && this.menuPanel) {
                    trigger.setAttribute('aria-haspopup', 'menu')
                    if (!trigger.hasAttribute('aria-expanded')) {
                        trigger.setAttribute('aria-expanded', 'false')
                    }
                }
            },

            rememberMenuOrigin(event) {
                if (this.menuPanel?.contains(event.target) && event.target.closest('[role="menuitem"]')) {
                    // Let the action handle the activation before dismissing its popup.
                    setTimeout(() => {
                        if (this.menuPanel.matches(':popover-open')) {
                            this.closeMenu(this.menuPanel.contains(document.activeElement))
                        }
                    }, 0)
                    return
                }

                const trigger = event.target.closest('.ec-event[role="button"]')
                if (trigger) {
                    this.menuOrigin = { trigger, x: event.clientX, y: event.clientY }
                }
            },

            menuItems() {
                return [...this.menuPanel.querySelectorAll('button:not(:disabled), a[href]')]
                    .filter(item => item.getClientRects().length)
            },

            syncMenu() {
                const panel = this.menuPanel
                const shown = panel.matches(':popover-open')
                if (!Alpine.$data(panel.closest('[calendar-context-menu]')).open
                    || panel.style.display === 'none' || !panel.querySelector('button, a[href]')) {
                    if (shown) {
                        this.hideMenuPanel(false)
                    }
                    return
                }
                if (shown) {
                    return
                }

                const trigger = this.$el.querySelector('.ec-event.gu-context-menu-open:is(:focus, :focus-within)')
                    ?? this.menuOrigin?.trigger
                    ?? this.$el.querySelector('.ec-event.gu-context-menu-open')
                const origin = this.menuOrigin?.trigger === trigger ? this.menuOrigin : null
                this.menuOrigin = null
                this.menuTrigger = trigger ?? null
                if (trigger) {
                    this.describeMenuTrigger(trigger)
                    trigger.setAttribute('aria-expanded', 'true')
                    panel.setAttribute('aria-label', trigger.innerText.trim())
                }

                panel.showPopover()
                const items = this.menuItems()
                items.forEach(item => item.setAttribute('role', 'menuitem'))
                const anchor = trigger?.getBoundingClientRect()
                const x = origin?.x ?? anchor?.left ?? 8
                const below = origin?.y ?? anchor?.bottom ?? 8
                const above = origin?.y ?? anchor?.top ?? 8
                const { width, height } = panel.getBoundingClientRect()
                const y = below + height > window.innerHeight - 8 ? above - height : below
                panel.style.setProperty('--agenda-menu-x', `${Math.max(8, Math.min(x, window.innerWidth - width - 8))}px`)
                panel.style.setProperty('--agenda-menu-y', `${Math.max(8, Math.min(y, window.innerHeight - height - 8))}px`)
                items[0]?.focus({ preventScroll: true })
            },

            hideMenuPanel(restoreFocus) {
                const trigger = this.menuTrigger
                this.menuTrigger = null
                this.menuPanel.hidePopover()
                trigger?.setAttribute('aria-expanded', 'false')
                if (restoreFocus && trigger?.isConnected) {
                    trigger.focus({ preventScroll: true })
                }
            },

            closeMenu(restoreFocus) {
                Alpine.$data(this.menuPanel.closest('[calendar-context-menu]')).closeMenu()
                this.hideMenuPanel(restoreFocus)
            },

            dismissMenuOutside(event) {
                if (this.menuPanel?.matches(':popover-open') && !this.menuPanel.contains(event.target)) {
                    this.closeMenu(false)
                }
            },

            handleMenuKey(event) {
                if (['Enter', ' '].includes(event.key) && event.target.matches('.ec-event[role="button"]')) {
                    this.menuOrigin = { trigger: event.target }
                }
                if (!this.menuPanel?.contains(event.target) || !this.menuPanel.matches(':popover-open')) {
                    return
                }
                if (event.key === 'Escape' || event.key === 'Tab') {
                    if (event.key === 'Escape') {
                        event.preventDefault()
                        event.stopPropagation()
                    }
                    this.closeMenu(true)
                    return
                }

                const items = this.menuItems()
                const index = items.indexOf(event.target)
                const next = {
                    ArrowDown: (index + 1) % items.length,
                    ArrowUp: (index - 1 + items.length) % items.length,
                    Home: 0,
                    End: items.length - 1,
                }[event.key]
                if (next !== undefined) {
                    event.preventDefault()
                    items[next]?.focus()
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
