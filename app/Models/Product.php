<?php

namespace App\Models;

use App\Casts\LocalizedTextMap;
use App\Enums\ProductLifecycleStatus;
use App\Services\Ai\BuyerVoice\BuyerVoiceCardObserver;
use App\Services\Localization\ProductLocalizedContentObserver;
use App\Services\ProductStructure\BasicProductStructureReconciler;
use App\Services\ProductStructure\ProductTypeByCategory;
use App\Support\Catalog\Exceptions\ProductMediaException;
use App\Support\Workspace\BelongsToWorkspace;
use App\Support\Workspace\WorkspaceContext;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

#[ObservedBy(BuyerVoiceCardObserver::class)]
class Product extends Model
{
    use BelongsToWorkspace;
    use HasFactory;

    protected $fillable = [
        'workspace_id',
        'onec_guid',
        'sku',
        'barcode_ean',
        'barcode_box',
        'name',
        'category_id',
        'data_source_id',
        'brand_id',
        'merchant_type',
        'unit',
        'min_order_quantity',
        'order_step',
        'package_quantity',
        'package_type',
        'units_per_box',
        'boxes_per_pallet',
        'lead_time_days',
        'net_weight',
        'gross_weight',
        'volume_m3',
        'depth_mm',
        'width_mm',
        'height_mm',
        'description',
        'images',
        'rozetka_category_id',
        'meta_title',
        'meta_description',
        'buyer_summary',
        'faq',
        'url',
        'is_active',
        'lifecycle_status',
        'category_confirmed',
        'synced_at',
    ];

    protected static function booted(): void
    {
        static::observe(ProductLocalizedContentObserver::class);

        static::creating(function (Product $product): void {
            $lifecycle = $product->lifecycle_status;

            if ($lifecycle instanceof ProductLifecycleStatus) {
                $product->setAttribute('is_active', $lifecycle->compatibilityIsActive());
            } else {
                $product->setAttribute(
                    'lifecycle_status',
                    $product->getAttribute('is_active') === false
                        ? ProductLifecycleStatus::Archived
                        : ProductLifecycleStatus::Active,
                );
            }

            $byCategory = app(ProductTypeByCategory::class);
            if ($product->getAttribute('product_type_id') !== null) {
                if ($byCategory->available()) {
                    $product->setAttribute('product_type_source', $product->getAttribute('product_type_source') ?? ProductTypeByCategory::BY_PERSON);
                }

                return;
            }

            $reconciler = app(BasicProductStructureReconciler::class);
            if (! $reconciler->available()) {
                return;
            }

            $workspaceId = (string) ($product->getAttribute('workspace_id') ?? app(WorkspaceContext::class)->id());
            $product->setAttribute('product_type_id', $reconciler->ensureWorkspace($workspaceId)->id);

            if ($product->category_id !== null && $byCategory->available()) {
                $product->setAttribute('workspace_id', $workspaceId);
                $type = $byCategory->typeFor($product);
                if ($type !== null) {
                    $product->setAttribute('product_type_id', $type);
                    $product->setAttribute('product_type_source', ProductTypeByCategory::BY_CATEGORY);
                }
            }
        });

        static::updating(function (Product $product): void {
            if ($product->isDirty('lifecycle_status')) {
                $status = $product->lifecycle_status;
                if ($status instanceof ProductLifecycleStatus) {
                    $product->setAttribute('is_active', $status->compatibilityIsActive());
                }
            } elseif ($product->isDirty('is_active')) {
                $product->setAttribute(
                    'lifecycle_status',
                    $product->is_active
                        ? ProductLifecycleStatus::Active
                        : ProductLifecycleStatus::Archived,
                );
            }

            // The word of a person was about the former category.
            if ($product->isDirty('category_id') && ! $product->isDirty('category_confirmed') && $product->category_confirmed) {
                $product->setAttribute('category_confirmed', false);
            }

            if ($product->isDirty('product_type_id') && ! $product->isDirty('product_type_source')) {
                if (app(ProductTypeByCategory::class)->available()) {
                    $product->setAttribute('product_type_source', ProductTypeByCategory::BY_PERSON);
                }
            } elseif ($product->isDirty(['category_id', 'category_confirmed']) && app(ProductTypeByCategory::class)->available()) {
                app(ProductTypeByCategory::class)->follow($product);
            }

            if ($product->isDirty('images') && Schema::hasTable('product_media')) {
                throw ProductMediaException::legacyWriteForbidden();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'images' => 'array',
            'is_active' => 'boolean',
            'category_confirmed' => 'boolean',
            'lifecycle_status' => ProductLifecycleStatus::class,
            'synced_at' => 'datetime',
            'min_order_quantity' => 'integer',
            'order_step' => 'integer',
            'net_weight' => 'decimal:3',
            'gross_weight' => 'decimal:3',
            'volume_m3' => 'decimal:6',
            // Per-locale text; the scalar columns above stay the primary-locale projection.
            'name_translations' => LocalizedTextMap::class,
            'description_translations' => LocalizedTextMap::class,
            'meta_title_translations' => LocalizedTextMap::class,
            'meta_description_translations' => LocalizedTextMap::class,
            'buyer_summary_translations' => LocalizedTextMap::class,
            'faq_translations' => LocalizedTextMap::class,
        ];
    }

    public function productType(): BelongsTo
    {
        return $this->belongsTo(ProductType::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function sourceCategories(): BelongsToMany
    {
        return $this->belongsToMany(SourceCategory::class, 'product_source_categories')
            ->using(ProductSourceCategory::class)
            ->withPivot(['workspace_id', 'id'])
            ->withTimestamps();
    }

    public function productSourceCategories(): HasMany
    {
        return $this->hasMany(ProductSourceCategory::class);
    }

    public function sourceRecords(): HasMany
    {
        return $this->hasMany(SourceRecord::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function variantAxes(): HasMany
    {
        return $this->hasMany(ProductVariantAxis::class)->orderBy('sort_order');
    }

    public function media(): HasMany
    {
        return $this->hasMany(ProductMedia::class)->orderBy('sort_order');
    }

    public function syncChannelSelections(): HasMany
    {
        return $this->hasMany(SyncConfigurationProductSelection::class, 'product_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)
            ->using(ProductTag::class)
            ->withPivot('workspace_id')
            ->withPivotValue('workspace_id', $this->relationWorkspaceId());
    }

    private function relationWorkspaceId(): string
    {
        return (string) ($this->getAttribute('workspace_id') ?? app(WorkspaceContext::class)->id());
    }
}
