<style>
    /* Permite que el encabezado y los KPIs del escritorio se adapten sin desbordes. */
    .fi-wi-stats-overview .fi-section {
        grid-template-columns: minmax(0, 1fr);
    }

    /* Evita ciclos de ResizeObserver en gráficos Chart.js dentro de cuadrículas flex/grid. */
    .fi-wi-chart,
    .fi-wi-chart .fi-section-content {
        min-width: 0;
        overflow: hidden;
    }

    /* Elimina la doble flecha nativa en selects estilizados por Filament (Chromium/WebKit). */
    select.fi-select-input {
        -webkit-appearance: none !important;
        -moz-appearance: none !important;
        appearance: none !important;
    }

    select.fi-select-input::picker-icon {
        display: none;
    }

    /* Permite que los 4 pasos del asistente clínico quepan en escritorio sin barra horizontal. */
    @media (width >= 1024px) {
        .fi-sc-wizard-header {
            grid-auto-columns: minmax(0, 1fr);
            overflow-x: hidden;
        }

        .fi-sc-wizard-header .fi-sc-wizard-header-step {
            min-width: 0;
        }

        .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn {
            width: 100%;
            padding-inline: 0.75rem;
            column-gap: 0.625rem;
        }

        .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn .fi-sc-wizard-header-step-text {
            width: auto;
            min-width: 0;
        }

        .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn .fi-sc-wizard-header-step-text .fi-sc-wizard-header-step-label {
            white-space: normal;
            line-height: 1.25;
        }

        .fi-sc-wizard-header .fi-sc-wizard-header-step .fi-sc-wizard-header-step-btn .fi-sc-wizard-header-step-text .fi-sc-wizard-header-step-description {
            white-space: normal;
            font-size: 0.75rem;
            line-height: 1.25;
        }
    }

    /* Evita que badges clínicos largos (condiciones, medicación) se recorten en tarjetas. */
    .fi-in-text .fi-badge {
        white-space: normal;
        text-align: start;
        max-width: 100%;
    }

    /* Barra de accesos rápidos del escritorio orientada a tareas por rol. */
    .sigcm-quick-bar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 0.75rem 1.25rem;
    }

    .sigcm-quick-bar__intro {
        display: flex;
        flex-direction: column;
        gap: 0.125rem;
        min-width: 0;
    }

    .sigcm-quick-bar__title {
        font-size: 1rem;
        font-weight: 600;
        line-height: 1.4;
        color: var(--gray-950);
    }

    :is(.dark) .sigcm-quick-bar__title {
        color: var(--color-white);
    }

    .sigcm-quick-bar__desc {
        font-size: 0.8125rem;
        line-height: 1.4;
        color: var(--gray-500);
    }

    :is(.dark) .sigcm-quick-bar__desc {
        color: var(--gray-400);
    }

    .sigcm-quick-bar__actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.5rem;
    }

    /* Evita recortes bruscos en barras de pestañas con varias secciones en móvil y escritorio. */
    .fi-page-content .fi-tabs {
        max-width: 100%;
        flex-wrap: wrap;
        row-gap: 0.25rem;
    }
</style>
