<?php

namespace App\Models;

use App\Enums\ExternalRecordLinkRemoteCatalogPresence;
use App\Enums\ExternalRecordLinkTrustOrigin;
use App\Support\Workspace\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids as HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class ExternalRecordLink extends Model
{
    use BelongsToWorkspace;
    use HasFactory;
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'connector_account_id',
        'product_id',
        'product_variant_id',
        'external_identifier',
        'trust_origin',
        'external_record_discriminator',
        'remote_catalog_presence',
        'established_by_workspace_user_id',
        'established_at',
    ];

    protected function casts(): array
    {
        return [
            'established_at' => 'datetime',
            'remote_catalog_presence' => ExternalRecordLinkRemoteCatalogPresence::class,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (ExternalRecordLink $link): void {
            $link->assertValidSubject();
        });
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function connectorAccount(): BelongsTo
    {
        return $this->belongsTo(ConnectorAccount::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function productVariant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function establishedByWorkspaceUser(): BelongsTo
    {
        return $this->belongsTo(WorkspaceUser::class, 'established_by_workspace_user_id');
    }

    public function hasMerchantConfirmedTrust(): bool
    {
        if ($this->trust_origin !== ExternalRecordLinkTrustOrigin::MerchantConfirmed->value) {
            return false;
        }

        if (! is_string($this->external_record_discriminator) || $this->external_record_discriminator === '') {
            return false;
        }

        if ($this->established_by_workspace_user_id === null || $this->established_at === null) {
            return false;
        }

        return true;
    }

    public function hasPlatformCreatedTrust(): bool
    {
        if ($this->trust_origin !== ExternalRecordLinkTrustOrigin::PlatformCreated->value) {
            return false;
        }

        if (! is_string($this->external_record_discriminator) || preg_match('/^[1-9][0-9]*$/', $this->external_record_discriminator) !== 1) {
            return false;
        }

        if ($this->established_by_workspace_user_id !== null || $this->established_at === null) {
            return false;
        }

        return true;
    }

    public function hasTrustedIdentity(): bool
    {
        return $this->hasMerchantConfirmedTrust() || $this->hasPlatformCreatedTrust();
    }

    public function isMarkedDeletedInRemote(): bool
    {
        return $this->remote_catalog_presence === ExternalRecordLinkRemoteCatalogPresence::DeletedInRemote;
    }

    public function hasActiveTrustedIdentity(): bool
    {
        return $this->hasTrustedIdentity() && ! $this->isMarkedDeletedInRemote();
    }

    private function assertValidSubject(): void
    {
        $hasProduct = $this->product_id !== null;
        $hasVariant = $this->product_variant_id !== null;

        if ($hasProduct === $hasVariant) {
            throw new InvalidArgumentException(
                'ExternalRecordLink requires exactly one of product_id or product_variant_id.',
            );
        }
    }
}
