<?php

namespace App\Models;

use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A product a person took out of a channel. The rule for new products never brings it back. */
class SyncConfigurationProductExclusion extends Model
{
    use BelongsToWorkspace;
    use HasUuids;

    protected $fillable = ['workspace_id', 'sync_configuration_id', 'product_id', 'excluded_by'];
}
