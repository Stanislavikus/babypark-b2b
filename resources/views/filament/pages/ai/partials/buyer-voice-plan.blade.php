@php $plan = $this->plan(); @endphp
<div class="border-t border-gray-200 pt-4 dark:border-gray-700">
    <p>
        {{ $plan['cost'] === null
            ? __('buyer_voice.no_ai_model')
            : __('buyer_voice.plan', ['products' => $plan['left'], 'models' => $plan['models'], 'collected' => $plan['collected'], 'new' => $plan['new'], 'cost' => $plan['cost']]) }}
    </p>
    <p class="{{ $muted }}">{{ __('buyer_voice.plan_hint') }}</p>
</div>
