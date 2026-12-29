{{-- What the chosen products would cost, before anything is sent. --}}
<dl class="text-sm">
    @foreach ([
        ['products', $plan->products, null],
        ['models', $plan->models, 'models_hint'],
        ['unknown', $plan->unknown, 'unknown_hint'],
        ['collected', $plan->collected, 'collected_hint'],
        ['new', $plan->models - $plan->collected, null],
        ['cost', $plan->cost === null ? '—' : '$'.\App\Services\Ai\BuyerVoice\BuyerVoicePlan::dollars($plan->cost), $plan->cost === null ? null : 'cost_hint'],
    ] as [$name, $value, $hint])
        @continue($name === 'unknown' && $value === 0)
        <div class="flex justify-between gap-4 border-t border-gray-200 py-2.5 first:border-0 dark:border-gray-700">
            <dt>
                {{ __('buyer_voice.launch.'.$name) }}
                @if ($hint !== null)
                    <span class="block text-gray-600 dark:text-gray-400">{{ __('buyer_voice.launch.'.$hint) }}</span>
                @endif
            </dt>
            <dd class="shrink-0 font-semibold">{{ $value }}</dd>
        </div>
    @endforeach
</dl>
@if ($plan->cost === null)
    <p class="text-sm text-warning-700 dark:text-warning-400">{{ __('buyer_voice.no_ai_model') }}</p>
@endif
