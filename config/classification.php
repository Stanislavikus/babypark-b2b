<?php

/** Sending of categories to an external system (docs/03-DOMAIN_MODEL.md, "Categories in Odoo"). A second lock: the switch of a receiver alone sends nothing. */
return [
    'sending' => (bool) env('CLASSIFICATION_SENDING', false),
];
