<style>
    /*
     * First-column inset — literal values from getComputedStyle(th).paddingLeft
     * on the live products page: 12px below 640px, 24px at 640px+ (px-3 / ps-6).
     */
    /*
     * UX-1 (U1): sticky table chrome — search/toolbar, selection row, filter chips.
     * Offset clears the Filament topbar (h-16). Scoped to tables marked in AppServiceProvider.
     */
    .fi-ta.bp-ta-sticky-chrome-table {
        --bp-filament-sticky-top: 4rem;
    }

    .fi-ta.bp-ta-sticky-chrome-table .bp-ta-sticky-chrome {
        position: sticky;
        top: var(--bp-filament-sticky-top);
        z-index: 20;
        background-color: rgb(249 250 251);
        box-shadow: 0 1px 0 0 rgb(229 231 235);
    }

    .dark .fi-ta.bp-ta-sticky-chrome-table .bp-ta-sticky-chrome {
        background-color: rgb(3 7 18);
        box-shadow: 0 1px 0 0 rgb(255 255 255 / 0.1);
    }

    .fi-ta.bp-ta-sticky-chrome-table .bp-ta-sticky-chrome:has(.fi-modal.fi-modal-open) {
        z-index: 50;
    }

    .fi-ta {
        --table-cell-inset: 12px;
    }

    @media (min-width: 640px) {
        .fi-ta {
            --table-cell-inset: 24px;
        }
    }

    .fi-ta thead th:first-child {
        padding-inline-start: var(--table-cell-inset) !important;
    }

    /* Shared Filament table toolbar layout (admin + cabinet). */
    .fi-ta-header-toolbar-search {
        flex: 1 1 0% !important;
        min-width: 0;
        margin-inline-start: 0 !important; /* override Filament 4 nth-child(2) ms-auto */
    }

    .fi-ta-header-toolbar-actions {
        flex-shrink: 0;
        margin-inline-start: 0; /* search already consumes middle space */
    }

    .fi-ta-header-toolbar-search .fi-ta-search-field {
        width: 100%;
        padding-inline-start: 0;
        box-sizing: border-box;
    }

    .fi-ta-header-toolbar > .ms-auto {
        flex-shrink: 0;
        gap: 0.75rem; /* gap-3 — filter, columns, cart icon, sum */
    }

    .fi-ta-header-toolbar > .flex.shrink-0:empty {
        display: none;
    }

    /* Filament always renders the leading toolbar action region, even when it has no controls. */
    .fi-ta-header-toolbar > .fi-ta-actions:not(:has(*)) {
        display: none;
    }


    /*
     * Project toolbar count badge: compact trailing badge stays inside the button,
     * after the label, with the button's normal right padding still visible.
     * This is the approved Workbench / Field Matrix placement.
     */
    .bp-toolbar-count-trigger .fi-btn-badge-ctn {
        position: static !important;
        inset: auto !important;
        transform: none !important;
        width: auto !important;
        background: transparent !important;
    }

    /*
     * Filament hardcodes the record-actions header to end alignment. Workbench
     * uses an action-priority sort header, so align that cell like normal columns.
     */
    .fi-ta-header-cell.fi-align-end:has(.bp-workbench-action-sort-header),
    .fi-ta-header-cell.fi-align-end:has(.bp-workbench-action-column-label) {
        text-align: start !important;
    }

    .fi-ta-header-cell.fi-align-end:has(.bp-workbench-action-sort-header) .fi-ta-header-cell-sort-btn {
        justify-content: flex-start !important;
    }

    /* Cart toolbar children participate in the parent icon-group flex gap. */
    .bp-cart-toolbar {
        display: contents;
    }

    /* Product list: hide ViewAction icon visually; row click uses recordAction('view'). */
    .bp-admin-row-view-action-hidden,
    .bp-workbench-row-view-action-hidden {
        display: none !important;
    }

    .fi-ta-actions-cell:has(.bp-admin-row-view-action-hidden) > .whitespace-nowrap {
        padding: 0;
        width: 0;
        overflow: hidden;
    }

    /*
     * Desktop SaaS navigation affordance: keep Filament's native sidebar state and
     * chevrons, but add the familiar hamburger glyph so collapse/expand intent is
     * immediately recognizable in both open and compact icon-rail states.
     */
    @media (min-width: 1024px) {
        #fi-main-sidebar .fi-sidebar-open-collapse-sidebar-btn,
        #fi-main-sidebar .fi-sidebar-close-collapse-sidebar-btn,
        .fi-topbar .fi-topbar-open-collapse-sidebar-btn,
        .fi-topbar .fi-topbar-close-collapse-sidebar-btn {
            width: auto !important;
            min-width: 2.5rem;
            gap: 0.2rem;
            padding-inline: 0.4rem !important;
        }

        #fi-main-sidebar .fi-sidebar-open-collapse-sidebar-btn::before,
        #fi-main-sidebar .fi-sidebar-close-collapse-sidebar-btn::before,
        .fi-topbar .fi-topbar-open-collapse-sidebar-btn::before,
        .fi-topbar .fi-topbar-close-collapse-sidebar-btn::before {
            content: '☰';
            display: inline-block;
            font-size: 0.8rem;
            font-weight: 700;
            line-height: 1;
        }
    }
</style>
