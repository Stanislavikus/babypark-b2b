import { Tabulator, AjaxModule, EditModule, FilterModule, FormatModule, FrozenColumnsModule, PageModule, ResponsiveLayoutModule, SortModule } from 'tabulator-tables';
import 'tabulator-tables/dist/css/tabulator.min.css';
import '../css/product-import.css';

document.addEventListener('alpine:init', () => {
    window.Alpine.data('productImportGrid', (wire, columns, locale, labels) => ({
    table: null,
    tableReady: false,
    initialDataLoaded: false,
    refreshPending: false,
    livewireListenerCleanup: null,
    async refreshGrid() {
        if (!this.table || !this.tableReady || !this.initialDataLoaded) {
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
        try {
            const row = cell.getRow();
            await wire.call('updateDraftCell', row.getData().row_key, cell.getField(), cell.getValue());
            if (this.table && this.tableReady) await this.table.replaceData();
        } catch (error) {
            console.error('Product import draft edit failed', error);
            if (this.table && this.tableReady) await this.table.replaceData();
        }
    },
    init() {
        if (!this.$refs.table || this.table) return;

        const allColumns = [
            { title: labels.source_row, field: 'source_row', width: 95, frozen: true, headerFilter: 'input', headerFilterPlaceholder: labels.filter },
            ...columns.map((column) => ({
                ...column,
                headerFilterPlaceholder: labels.filter,
                cellEdited: (cell) => this.persistEditedCell(cell),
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
            ajaxRequestFunc: (_url, _config, params) => wire.call('gridData', params),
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
            if (this.refreshPending) void this.refreshGrid();
        });
        this.table.on('dataProcessed', () => {
            this.initialDataLoaded = true;
            if (this.refreshPending) void this.refreshGrid();
        });

        this.livewireListenerCleanup = window.Livewire.on('product-import-grid-refresh', () => this.refreshGrid());
    },
    destroy() {
        this.livewireListenerCleanup?.();
        this.livewireListenerCleanup = null;
        this.table?.destroy();
        this.table = null;
        this.tableReady = false;
        this.initialDataLoaded = false;
        this.refreshPending = false;
    },
    }));
}, { once: true });
