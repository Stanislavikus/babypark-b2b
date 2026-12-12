import { Tabulator, AjaxModule, EditModule, FilterModule, FormatModule, FrozenColumnsModule, PageModule, ResponsiveLayoutModule, SortModule } from 'tabulator-tables';
import 'tabulator-tables/dist/css/tabulator.min.css';
import '../css/product-import.css';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('productImportGrid', (wire, columns, locale, labels) => ({
    labels,
    table: null,
    tableReady: false,
    initialDataLoaded: false,
    activeGridRequests: 0,
    pendingEditCount: 0,
    pendingEditWaiters: [],
    editSaveQueue: Promise.resolve(),
    failedEditKeys: [],
    hasEditError: false,
    cellEditing: false,
    refreshPending: false,
    refreshFlushScheduled: false,
    livewireListenerCleanup: null,
    nextButtonHandler: null,
    gridIsBusy() {
        return this.activeGridRequests > 0 || this.pendingEditCount > 0 || this.cellEditing;
    },
    waitForPendingEdits() {
        if (this.pendingEditCount === 0 && !this.cellEditing) return Promise.resolve();

        return new Promise((resolve) => this.pendingEditWaiters.push(resolve));
    },
    resolvePendingEditWaiters() {
        if (this.pendingEditCount > 0 || this.cellEditing) return;

        this.pendingEditWaiters.splice(0).forEach((resolve) => resolve());
    },
    schedulePendingRefresh() {
        if (
            !this.refreshPending
            || !this.table
            || !this.tableReady
            || !this.initialDataLoaded
            || this.gridIsBusy()
            || this.refreshFlushScheduled
        ) {
            return;
        }

        this.refreshFlushScheduled = true;
        setTimeout(() => {
            this.refreshFlushScheduled = false;

            if (this.refreshPending && !this.gridIsBusy()) {
                void this.refreshGrid();
            }
        }, 0);
    },
    async refreshGrid() {
        if (!this.table || !this.tableReady || !this.initialDataLoaded) {
            this.refreshPending = true;
            return;
        }

        if (this.gridIsBusy()) {
            this.refreshPending = true;
            return;
        }

        this.refreshPending = false;

        if (this.table.getPage() > 1) {
            await this.table.setPage(1);
            return;
        }

        await this.table.replaceData();
    },
    async persistEditedCell(cell) {
        const row = cell.getRow();
        const rowKey = row.getData().row_key;
        const field = cell.getField();
        const value = cell.getValue();
        const editKey = rowKey + ':' + field;

        this.failedEditKeys = this.failedEditKeys.filter((key) => key !== editKey);
        this.hasEditError = this.failedEditKeys.length > 0;
        this.pendingEditCount++;

        const save = this.editSaveQueue.then(() => wire.call('updateDraftCell', rowKey, field, value));
        this.editSaveQueue = save.catch(() => undefined);

        try {
            await save;
        } catch (error) {
            console.error('Product import draft edit failed', error);
            this.failedEditKeys = [...new Set([...this.failedEditKeys, editKey])];
            this.hasEditError = true;
        } finally {
            this.pendingEditCount--;
            this.resolvePendingEditWaiters();
            this.refreshPending = true;
            this.schedulePendingRefresh();
        }
    },
    init() {
        if (!this.$refs.table || this.table) return;

        this.nextButtonHandler = (event) => {
            const target = event.target;
            const button = target instanceof Element ? target.closest('.fi-fo-wizard-next-btn') : null;

            if (!button || (!this.pendingEditCount && !this.cellEditing && !this.hasEditError)) return;

            event.preventDefault();
            event.stopImmediatePropagation();

            if (this.hasEditError) return;

            void this.waitForPendingEdits().then(() => {
                if (this.hasEditError) return;

                const nextButton = [...document.querySelectorAll('.fi-fo-wizard-next-btn')]
                    .find((candidate) => candidate.getClientRects().length > 0);
                nextButton?.click();
            });
        };
        document.addEventListener('click', this.nextButtonHandler, true);

        const allColumns = [
            { title: labels.source_row, field: 'source_row', width: 95, frozen: true, headerFilter: 'input', headerFilterPlaceholder: labels.filter },
            ...columns.map((column) => ({
                ...column,
                headerFilterPlaceholder: labels.filter,
                cellEdited: (cell) => {
                    const save = this.persistEditedCell(cell);
                    this.cellEditing = false;
                    this.resolvePendingEditWaiters();

                    return save;
                },
            })),
            { title: labels.errors, field: '_errors_text', minWidth: 240, formatter: 'textarea', headerFilter: 'input', headerFilterPlaceholder: labels.filter, headerFilterFunc: 'like' },
            { title: labels.normalized, field: '_normalized_text', minWidth: 190, formatter: 'textarea' },
            { title: labels.warnings, field: '_warnings_text', minWidth: 200, formatter: 'textarea' },
        ];

        this.table = new Tabulator(this.$refs.table, {
            index: 'row_key',
            height: '560px',
            layout: 'fitDataStretch',
            responsiveLayout: 'hide',
            placeholder: labels.empty,
            columns: allColumns,
            pagination: true,
            paginationMode: 'remote',
            paginationSize: 50,
            paginationSizeSelector: [25, 50, 100],
            sortMode: 'remote',
            filterMode: 'remote',
            ajaxURL: '/product-import-draft',
            ajaxRequestFunc: async (_url, _config, params) => {
                this.activeGridRequests++;

                try {
                    return await wire.call('gridData', params);
                } finally {
                    this.activeGridRequests--;
                    this.schedulePendingRefresh();
                }
            },
            langs: {
                [locale]: {
                    pagination: {
                        first: labels.first,
                        first_title: labels.first_title,
                        last: labels.last,
                        last_title: labels.last_title,
                        prev: labels.prev,
                        prev_title: labels.prev_title,
                        next: labels.next,
                        next_title: labels.next_title,
                        all: labels.all,
                        page_size: labels.page_size,
                        page_title: labels.page_title,
                    },
                },
            },
            locale,
        }, [AjaxModule, EditModule, FilterModule, FormatModule, FrozenColumnsModule, PageModule, ResponsiveLayoutModule, SortModule]);

        this.table.on('tableBuilt', () => {
            this.tableReady = true;
            this.schedulePendingRefresh();
        });
        this.table.on('dataProcessed', () => {
            this.initialDataLoaded = true;
            this.schedulePendingRefresh();
        });
        this.table.on('cellEditing', () => {
            this.cellEditing = true;
        });
        this.table.on('cellEditCancelled', () => {
            this.cellEditing = false;
            this.resolvePendingEditWaiters();
            this.schedulePendingRefresh();
        });

        this.livewireListenerCleanup = window.Livewire.on('product-import-grid-refresh', () => this.refreshGrid());
    },
    destroy() {
        this.livewireListenerCleanup?.();
        this.livewireListenerCleanup = null;

        if (this.nextButtonHandler) {
            document.removeEventListener('click', this.nextButtonHandler, true);
            this.nextButtonHandler = null;
        }

        this.table?.destroy();
        this.table = null;
        this.tableReady = false;
        this.initialDataLoaded = false;
        this.activeGridRequests = 0;
        this.pendingEditCount = 0;
        this.pendingEditWaiters = [];
        this.editSaveQueue = Promise.resolve();
        this.failedEditKeys = [];
        this.hasEditError = false;
        this.cellEditing = false;
        this.refreshPending = false;
        this.refreshFlushScheduled = false;
    },
    }));
}, { once: true });
