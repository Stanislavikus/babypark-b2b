<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One value the merchant asked the platform to add to a list in a sales channel. */
final class ChannelOptionCreation extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    /** The request was sent and its result is not confirmed yet. */
    public const string SENT = 'sent';

    /** The new value was read back from the channel. */
    public const string CREATED = 'created';

    /** The channel already had this value, nothing was written. */
    public const string FOUND = 'found';

    public const string FAILED = 'failed';

    protected $fillable = [
        'workspace_id',
        'connector_account_id',
        'external_field_key',
        'internal_option_key',
        'label',
        'status',
        'reason',
        'http_status',
        'external_option_value',
        'requested_by_user_id',
    ];

    protected function casts(): array
    {
        return ['http_status' => 'integer'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function connectorAccount(): BelongsTo
    {
        return $this->belongsTo(ConnectorAccount::class);
    }

    public function requestedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
