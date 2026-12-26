<?php

namespace App\Services\Sources\Odoo;

use App\Support\Connectors\Transport\ConnectorDestinationResolver;
use App\Support\Connectors\Transport\ConnectorTransportDeadline;
use App\Support\Connectors\Transport\ConnectorTransportLimits;
use App\Support\Connectors\Transport\MonotonicClock;
use App\Support\Connectors\Transport\SystemMonotonicClock;
use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;

final class OdooBaseUrlValidator
{
    public function __construct(
        private readonly ConnectorDestinationResolver $destinationResolver,
        private readonly MonotonicClock $clock = new SystemMonotonicClock,
    ) {}

    public function assertAcceptable(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);

        if ($trimmed === '') {
            throw new InvalidArgumentException(__('odoo.connection.validation.url_required'));
        }

        if (! str_starts_with(mb_strtolower($trimmed), 'https://')) {
            throw new InvalidArgumentException(__('odoo.connection.validation.https_only'));
        }

        $normalized = rtrim($trimmed, '/');

        $deadline = ConnectorTransportDeadline::fromLimits(new ConnectorTransportLimits(5, 10, 1024), $this->clock);

        try {
            $this->destinationResolver->resolveAndValidate(new Uri($normalized.'/json/2'), $deadline);
        } catch (\Throwable) {
            throw new InvalidArgumentException(__('odoo.connection.validation.url_blocked'));
        }

        return $normalized;
    }
}
