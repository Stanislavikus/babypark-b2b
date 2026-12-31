<?php

/*
| Our layer over the Laravel AI SDK. Keys, models and working prices are data of the
| connection owner (ai_connections, ai_models), never configuration. `config/ai.php` belongs to the SDK and
| its environment keys are not used by the platform.
*/

return [
    // A driver is added here only after its key, usage and error handling are covered by tests.
    'drivers' => [
        'anthropic' => [
            'kind' => 'model',
            'label' => 'Anthropic (Claude)',
            'keys_url' => 'https://platform.claude.com/settings/keys',
            'models_url' => 'https://api.anthropic.com/v1/models',
            // One search a model makes by itself; reading a page costs only its tokens. Checked 2026-12-26:
            // platform.claude.com/docs/en/about-claude/pricing. A driver without this price gets no web tools.
            'web_search_price_usd' => '0.01',
        ],
        'gemini' => [
            'kind' => 'model',
            'label' => 'Google (Gemini)',
            'keys_url' => 'https://aistudio.google.com/apikey',
            'models_url' => 'https://generativelanguage.googleapis.com/v1beta/models',
        ],
        'openai' => [
            'kind' => 'model',
            'label' => 'OpenAI (GPT)',
            'keys_url' => 'https://platform.openai.com/api-keys',
            'models_url' => 'https://api.openai.com/v1/models',
        ],
        // Search data, not language models. The access check must be free of charge.
        'dataforseo' => [
            'kind' => 'data',
            'label' => 'DataForSEO',
            'keys_url' => 'https://app.dataforseo.com/api-access',
            'credentials' => ['login', 'password'],
            'account_url' => 'https://api.dataforseo.com/v3/appendix/user_data',
        ],
        // Has no documented free request, so its key is stored without a check.
        'serper' => [
            'kind' => 'data',
            'label' => 'Serper',
            'keys_url' => 'https://serper.dev/api-keys',
            'account_url' => null,
        ],
    ],

    /*
    | USD per 1M tokens [input, output], standard tier. A hint offered in the price form; the source of truth
    | is `ai_models`. Checked 2026-12-22: platform.claude.com/docs/en/about-claude/pricing,
    | ai.google.dev/gemini-api/docs/pricing. OpenAI checked 2026-12-23: developers.openai.com/api/docs/pricing.
    */
    'default_price_hints' => [
        'claude-haiku-5-5' => ['0.10', '0.50'],
        'claude-sonnet-5-6' => ['2', '10'],
        'claude-opus-5-6' => ['4', '20'],
        'gemini-3.1-flash-lite' => ['0.25', '1.50'],
        'gemini-3.5-flash' => ['1.50', '9'],
        'gemini-2.5-flash-lite' => ['0.10', '0.40'],
        'gemini-2.5-flash' => ['0.30', '2.50'],
        'gpt-6-luna' => ['0.10', '0.50'],
        'gpt-6.1-terra' => ['1', '5'],
        'gpt-6.2-sol' => ['2', '10'],
    ],

    /*
    | Requests to search data services with the price of one unit in USD, standard queue. Checked 2026-12-25:
    | dataforseo.com/pricing/merchant/google-shopping-api. The Serper price depends on the credits bought: the highest
    | is taken, so the estimate is never too low.
    */
    'data_requests' => [
        'shopping_search' => [
            'url' => 'https://api.dataforseo.com/v3/merchant/google/products/task_post',
            'result_url' => 'https://api.dataforseo.com/v3/merchant/google/products/task_get/advanced',
            'price_usd' => '0.001',
        ],
        'shopping_reviews' => [
            'url' => 'https://api.dataforseo.com/v3/merchant/google/reviews/task_post',
            'result_url' => 'https://api.dataforseo.com/v3/merchant/google/reviews/task_get/advanced',
            'price_usd' => '0.00075',
        ],
        'web_search' => [
            'url' => 'https://google.serper.dev/search',
            'price_usd' => '0.001',
        ],
    ],

    /*
    | Models whose provider charges several times more for the whole request when its prompt is longer than a threshold;
    | everything the model read by itself counts as the prompt. Keyed by the model id with dots as underscores.
    | Checked 2026-12-26: platform.claude.com/docs/en/about-claude/pricing.
    */
    'long_prompts' => [
        'claude-haiku-5-5' => ['above' => 100_000, 'times' => '5'],
    ],

    'limits' => [
        // Some models charge several times more above 100k input tokens; one product never needs that much.
        'max_input_tokens' => 50_000,
        'max_output_tokens' => 16_000,
    ],

    // Upper estimates for the budget: what one search result and one read page add to the input of a model.
    'web_tools' => [
        'tokens_per_search' => 8_000,
        'tokens_per_fetch' => 15_000,
        'timeout' => 600,
    ],

    'timeouts' => [
        'request' => 120,
        'model_list' => 20,
    ],

    // Must exceed the request timeout including one SDK retry.
    'stale_reservation_minutes' => 15,

    // Which characteristics are proven without a person: `primary_or_two` is in force (ADR-117, ADR-124), `best_supported` is
    // proposed and compared (ADR-126). The owner decides.
    // `clear_sites` also leaves out sites that contradict themselves (ADR-128).
    'characteristics_rule' => env('CHARACTERISTICS_RULE', 'primary_or_two'),
];
