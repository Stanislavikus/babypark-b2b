<?php

namespace App\Services\Sources\Odoo;

use App\Models\ConnectorAccount;
use App\Models\DataSource;
use App\Models\SourceRecord;
use App\Models\SourceSyncCursor;
use App\Services\Sources\Odoo\Exceptions\OdooClientException;
use App\Services\Sources\Records\SourceCursorStore;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Asks Odoo whether a read that reported success really took everything. A successful run alone proves nothing:
 * it may have stopped before asking for new products.
 */
final class OdooImportLagCheck
{
    public const string SCOPE = 'product.template:lag';

    public const string BEHIND = 'import_behind';

    /** A change younger than this may still be waiting for the next read. */
    private const int GRACE_MINUTES = 60;

    public function __construct(
        private readonly OdooJson2Client $client,
        private readonly OdooIntakeSinceService $intakeSince,
        private readonly SourceCursorStore $cursorStore,
    ) {}

    public function run(DataSource $source): void
    {
        $read = $this->cursor($source, OdooProductReader::SCOPE_TEMPLATE);
        // Nothing was read yet, or a long read is still going on page by page.
        if (! is_string($read['write_date'] ?? null) || ($read['resume'] ?? false) === true) {
            return;
        }

        try {
            $missed = $this->oldestMissed($source, $read['write_date']);
        } catch (OdooClientException) {
            // An unreachable Odoo is reported by the read itself. The last verdict stays.
            return;
        }

        $before = $this->cursor($source, self::SCOPE)['found'] ?? 0;
        $token = $this->cursorStore->acquire($source, self::SCOPE);
        if ($token === null) {
            return;
        }

        if ($missed === null) {
            $this->cursorStore->advance($source, self::SCOPE, $token, ['found' => 0]);

            return;
        }

        // The run that fills the limit of old products stops by design; the next one goes on. So one finding is not enough.
        if ($before === 0) {
            $this->cursorStore->advance($source, self::SCOPE, $token, ['found' => 1]);

            return;
        }

        $this->cursorStore->fail($source, self::SCOPE, $token, self::BEHIND, 'Changed in Odoo at '.$missed.' UTC and not read.');
        Log::error('Odoo import is behind although its reads succeed.', ['data_source_id' => $source->id, 'since' => $missed]);
    }

    private function oldestMissed(DataSource $source, string $readUntil): ?string
    {
        $account = ConnectorAccount::withoutWorkspaceScope()->where('workspace_id', $source->workspace_id)
            ->findOrFail(OdooSourceSettings::from($source)->connectorAccountId);
        // The database and the companies stand in the account: the check must see what the read sees.
        $settings = OdooSourceSettings::from($source, $account);

        $domain = [
            '&',
            ['write_date', '>', $readUntil],
            ['write_date', '<', CarbonImmutable::now('UTC')->subMinutes(self::GRACE_MINUTES)->format('Y-m-d H:i:s')],
        ];
        if ($settings->readScope->maxTemplates !== null) {
            $domain = OdooReadScope::withoutUnknownOldTemplates(
                $domain,
                SourceRecord::withoutWorkspaceScope()
                    ->where('workspace_id', $source->workspace_id)
                    ->where('data_source_id', $source->id)
                    ->where('external_model', OdooProductReader::SCOPE_TEMPLATE)
                    ->pluck('external_id')->map(fn (string $id): int => (int) $id)->all(),
                $this->intakeSince->boundary($source->settings['intake_since'] ?? null),
            );
        }

        $answer = $this->client->call($account, OdooProductReader::SCOPE_TEMPLATE, 'search_read', [
            'domain' => $settings->readScope->mergeWithPaginationDomain($domain, false),
            'fields' => ['id', 'write_date'],
            'limit' => 1,
            'order' => 'write_date asc, id asc',
            'context' => ['active_test' => false, ...($settings->companyIds ? ['allowed_company_ids' => $settings->companyIds] : [])],
        ], $settings->odooDatabase, $settings->fieldMap);
        $row = ($answer['records'] ?? $answer)[0] ?? null;

        return is_array($row) && is_string($row['write_date'] ?? null) ? $row['write_date'] : null;
    }

    /** @return array<string, mixed> */
    private function cursor(DataSource $source, string $scope): array
    {
        $cursor = SourceSyncCursor::withoutWorkspaceScope()
            ->where('workspace_id', $source->workspace_id)
            ->where('data_source_id', $source->id)
            ->where('scope', $scope)
            ->first()?->cursor;

        return is_array($cursor) ? $cursor : [];
    }
}
