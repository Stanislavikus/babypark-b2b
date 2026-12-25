<?php

/*
| Weights of the completeness percent (ADR-015). Raise the version when a weight changes,
| so that a percent shown before the change can be told apart from one shown after it.
*/
return [
    'version' => 1,
    // Share of the percent given by required data. Below it the product is not ready.
    'required_share' => 70,
    // Highest percent while at least one required value is missing.
    'incomplete_ceiling' => 69,
    // SEO completeness is a second value (ADR-099): a description with fewer words says too little for a search.
    'seo_description_words' => 200,
];
