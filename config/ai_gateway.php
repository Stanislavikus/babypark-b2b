<?php

/*
| Our layer over the Laravel AI SDK. Keys, models and working prices are workspace data
| (ai_connections, ai_models), never configuration. `config/ai.php` belongs to the SDK and
| its environment keys are not used by the platform.
*/

return [
    // A driver is added here only after its key, usage and error handling are covered by tests.
    'drivers' => [
        'anthropic' => [
            'label' => 'Anthropic (Claude)',
            'keys_url' => 'https://platform.claude.com/settings/keys',
            'models_url' => 'https://api.anthropic.com/v1/models',
        ],
        'gemini' => [
            'label' => 'Google (Gemini)',
            'keys_url' => 'https://aistudio.google.com/apikey',
            'models_url' => 'https://generativelanguage.googleapis.com/v1beta/models',
        ],
    ],

    /*
    | USD per 1M tokens [input, output], standard tier. A hint offered in the price form; the source of truth
    | is `ai_models`. Checked 2026-12-22: platform.claude.com/docs/en/about-claude/pricing,
    | ai.google.dev/gemini-api/docs/pricing.
    */
    'default_price_hints' => [
        'claude-haiku-5-5' => ['0.10', '0.50'],
        'claude-sonnet-5-6' => ['2', '10'],
        'claude-opus-5-6' => ['4', '20'],
        'gemini-3.1-flash-lite' => ['0.25', '1.50'],
        'gemini-3.5-flash' => ['1.50', '9'],
        'gemini-2.5-flash-lite' => ['0.10', '0.40'],
        'gemini-2.5-flash' => ['0.30', '2.50'],
    ],

    'limits' => [
        // Some models charge several times more above 100k input tokens; one product never needs that much.
        'max_input_tokens' => 50_000,
        'max_output_tokens' => 16_000,
    ],

    'timeouts' => [
        'request' => 120,
        'model_list' => 20,
    ],

    // Must exceed the request timeout including one SDK retry.
    'stale_reservation_minutes' => 15,
];
