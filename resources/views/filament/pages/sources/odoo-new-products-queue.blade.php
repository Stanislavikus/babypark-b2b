<x-filament-panels::page>
    @if (is_array($healthView))
        @include('filament.pages.sources.partials.odoo-health', ['health' => $healthView])
    @endif

    @if ($line = $this->autoIntakeStatsLine())
        <p class="mb-3 text-sm text-gray-600 dark:text-gray-400">{{ $line }}</p>
    @endif

    <div class="mb-4 flex flex-wrap gap-2">
        @foreach ([
            \App\Services\Sources\Odoo\OdooIntakeQueueQuery::TAB_NEW => 'odoo.queue.tabs.new',
            \App\Services\Sources\Odoo\OdooIntakeQueueQuery::TAB_DISMISSED => 'odoo.queue.tabs.dismissed',
            \App\Services\Sources\Odoo\OdooIntakeQueueQuery::TAB_BASELINE => 'odoo.queue.tabs.baseline',
            \App\Services\Sources\Odoo\OdooIntakeQueueQuery::TAB_REMOTE_SKU_CHANGES => 'odoo.queue.tabs.changes',
        ] as $tabKey => $labelKey)
            <x-filament::button
                size="sm"
                :color="$tab === $tabKey ? 'primary' : 'gray'"
                wire:click="setTab('{{ $tabKey }}')"
            >
                {{ __($labelKey) }}
            </x-filament::button>
        @endforeach
    </div>

    {{ $this->table }}
</x-filament-panels::page>