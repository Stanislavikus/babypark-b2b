<?php

/** Sending of categories to an external system (ADR-135). A second lock: the switch of a receiver alone sends nothing. */
return [
    'sending' => (bool) env('CLASSIFICATION_SENDING', false),
];
