<?php

namespace App\Services\Sources\Odoo\Write;

use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooBadRequestException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use App\Services\Sources\Odoo\Exceptions\OdooNotFoundException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Odoo\Exceptions\OdooTransientException;
use App\Support\Connectors\Transport\ConnectorTransportException;

final class OdooWriteFailureClassifier
{
    /**
     * @return array{reason: string, http_status: ?int}
     */
    public function classify(\Throwable $throwable): array
    {
        if ($throwable instanceof OdooWriteCallException) {
            return ['reason' => $throwable->failureReason, 'http_status' => $throwable->httpStatus];
        }

        if ($throwable instanceof OdooAuthException) {
            return ['reason' => 'auth', 'http_status' => 401];
        }

        if ($throwable instanceof OdooForbiddenException) {
            return ['reason' => 'forbidden', 'http_status' => 403];
        }

        if ($throwable instanceof OdooBadRequestException) {
            return ['reason' => 'rejected_http', 'http_status' => 422];
        }

        if ($throwable instanceof OdooNotFoundException) {
            return ['reason' => 'endpoint_missing', 'http_status' => 404];
        }

        if ($throwable instanceof OdooTransientException) {
            return ['reason' => 'transport', 'http_status' => null];
        }

        if ($throwable instanceof ConnectorTransportException) {
            return ['reason' => 'transport', 'http_status' => null];
        }

        if ($throwable instanceof OdooProtocolException) {
            return ['reason' => 'protocol', 'http_status' => null];
        }

        return ['reason' => 'protocol', 'http_status' => null];
    }
}
