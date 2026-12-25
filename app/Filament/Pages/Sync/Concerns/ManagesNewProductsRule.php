<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Enums\ProductChannelIntakeMode;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConnectorAccount;
use App\Models\SyncConfiguration;
use App\Models\User;
use App\Services\Sync\MagentoWorkbenchProductsSyncConfigurationResolver;
use App\Services\Sync\ProductChannelIntakeRuleService;
use App\Support\Sync\ProductChannel\ProductChannelIntakeRule;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/** Set once in the settings of the channel, so it takes no place above the table of every day. */
trait ManagesNewProductsRule
{
    public function newProductsRuleAction(): Action
    {
        return Action::make('newProductsRule')
            ->label(__('product_channels.workbench.new_products.action'))
            ->visible(fn (): bool => $this->newProductsConfigurationId() !== null)
            ->slideOver()
            ->modalHeading(__('product_channels.workbench.new_products.heading'))
            ->modalDescription(__('product_channels.workbench.new_products.description'))
            ->modalSubmitActionLabel(__('product_channels.workbench.new_products.submit'))
            ->fillForm(function (): array {
                $rule = $this->newProductsRule();

                return [
                    'mode' => $rule->mode->value,
                    'category_ids' => $rule->categoryIds,
                    'brand_ids' => $rule->brandIds,
                ];
            })
            ->schema([
                Radio::make('mode')
                    ->hiddenLabel()
                    ->options(ProductChannelIntakeMode::options())
                    ->live()
                    ->required(),
                Select::make('category_ids')
                    ->label(__('product_channels.workbench.new_products.categories'))
                    ->helperText(__('product_channels.workbench.new_products.categories_help'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => $this->workspaceNames(Category::withoutWorkspaceScope()))
                    ->visible(fn (Get $get): bool => $get('mode') === ProductChannelIntakeMode::Conditions->value),
                Select::make('brand_ids')
                    ->label(__('product_channels.workbench.new_products.brands'))
                    ->helperText(__('product_channels.workbench.new_products.brands_help'))
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => $this->workspaceNames(Brand::withoutWorkspaceScope()))
                    ->visible(fn (Get $get): bool => $get('mode') === ProductChannelIntakeMode::Conditions->value),
            ])
            ->action(function (array $data): void {
                $user = Auth::user();
                $configurationId = $this->newProductsConfigurationId();
                abort_unless($user instanceof User && $configurationId !== null, 403);

                app(ProductChannelIntakeRuleService::class)->save(
                    $user,
                    $this->resolveSyncSetupWorkspace(),
                    $configurationId,
                    ProductChannelIntakeMode::from((string) $data['mode']),
                    array_map('intval', $data['category_ids'] ?? []),
                    array_values($data['brand_ids'] ?? []),
                );

                Notification::make()->success()->title(__('product_channels.workbench.new_products.saved'))->send();
            });
    }

    public function newProductsRule(): ProductChannelIntakeRule
    {
        $configurationId = $this->newProductsConfigurationId();
        $configuration = $configurationId === null ? null : SyncConfiguration::withoutWorkspaceScope()
            ->where('workspace_id', $this->resolveSyncSetupWorkspace()->id)
            ->find($configurationId);

        return $configuration === null
            ? new ProductChannelIntakeRule
            : app(ProductChannelIntakeRuleService::class)->ruleFor($configuration);
    }

    /** @return array<int|string, string> */
    private function workspaceNames(Builder $query): array
    {
        return $query
            ->where('workspace_id', $this->resolveSyncSetupWorkspace()->id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }

    /** Null until the channel has a configuration; the first added product creates it. */
    private function newProductsConfigurationId(): ?string
    {
        $account = ConnectorAccount::withoutWorkspaceScope()
            ->where('workspace_id', $this->resolveSyncSetupWorkspace()->id)
            ->find($this->accountId);

        return $account === null
            ? null
            : app(MagentoWorkbenchProductsSyncConfigurationResolver::class)->resolveOptionalConfigurationId($account);
    }
}
