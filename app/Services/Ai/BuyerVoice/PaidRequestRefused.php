<?php

namespace App\Services\Ai\BuyerVoice;

use RuntimeException;

/** The work was agreed as free, and a paid request turned out to be needed. Nothing was sent. */
final class PaidRequestRefused extends RuntimeException {}
