<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Services\Sources\Odoo\Exceptions\OdooAuthException;
use App\Services\Sources\Odoo\Exceptions\OdooBadRequestException;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
use App\Services\Sources\Odoo\Exceptions\OdooForbiddenException;
use App\Services\Sources\Odoo\Exceptions\OdooNotFoundException;
use App\Services\Sources\Odoo\Exceptions\OdooProtocolException;
use App\Services\Sources\Odoo\Exceptions\OdooTransientException;
use Illuminate\Support\Facades\Log;

final class OdooConnectionChecker
{
    public function __construct(
        private readonly OdooJson2Client $client,
    ) {}

    public function check(ConnectorAccount $account): OdooConnectionCheckResult
    {
        $settings = is_array($account->settings) ? $account->settings : [];
        $odooDb = isset($settings['odoo_db']) && is_string($settings['odoo_db']) ? $settings['odoo_db'] : null;

        try {
            $response = $this->client->call(
                $account,
                'product.template',
                'search_count',
                [
                    'domain' => [],
                    'context' => ['active_test' => false],
                ],
                $odooDb,
            );
        } catch (OdooAuthException) {
            Log::info('Odoo connection check failed: auth_failed.');

            return new OdooConnectionCheckResult('auth_failed', logMessage: 'auth_failed');
        } catch (OdooForbiddenException) {
            Log::info('Odoo connection check failed: forbidden.');

            return new OdooConnectionCheckResult('forbidden', logMessage: 'forbidden');
        } catch (OdooNotFoundException) {
            Log::info('Odoo connection check failed: not_found.');

            return new OdooConnectionCheckResult('not_found', logMessage: 'not_found');
        } catch (OdooTransientException) {
            Log::info('Odoo connection check failed: transient.');

            return new OdooConnectionCheckResult('transient', logMessage: 'transient');
        } catch (OdooBadRequestException|OdooProtocolException) {
            Log::info('Odoo connection check failed: protocol_error.');

            return new OdooConnectionCheckResult('protocol_error', logMessage: 'protocol_error');
        } catch (OdooClientException $exception) {
            report($exception);
            Log::info('Odoo connection check failed: protocol_error.');

            return new OdooConnectionCheckResult('protocol_error', logMessage: 'protocol_error');
        }

        $count = $response['result'] ?? $response['count'] ?? $response['records'] ?? null;

        if (is_array($count) && isset($count[0]) && is_numeric($count[0])) {
            $count = (int) $count[0];
        }

        if (! is_int($count)) {
            Log::info('Odoo connection check failed: protocol_error (count).');

            return new OdooConnectionCheckResult('protocol_error', logMessage: 'protocol_error');
        }

        Log::info('Odoo connection check succeeded.', ['template_count' => $count]);

        return new OdooConnectionCheckResult('ok', templateCount: $count, logMessage: 'ok');
    }
}
