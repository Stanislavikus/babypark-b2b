<?php

namespace App\Filament\Pages\Sync\Concerns;

use App\Models\User;
use App\Services\Localization\ContentLocaleResolver;
use App\Services\Sync\AdobeProductExportSetupAuthorizationService;
use App\Support\Connectors\AdobePaaS\StoreView\AdobeStoreView;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use RuntimeException;

/** Which language each shop of the channel gets. The languages of the shops are read from Magento, a person only confirms them. */
trait ManagesStoreViewLanguages
{
    /** @var array<string, string> shop name by store view code */
    #[Locked]
    public array $storeViewNames = [];

    public function storeViewLanguagesAction(): Action
    {
        return Action::make('storeViewLanguages')
            ->label(__('product_channels.workbench.languages.action'))
            ->visible(fn (): bool => $this->newProductsConfigurationId() !== null && $this->setupUsable)
            ->slideOver()
            ->modalHeading(__('product_channels.workbench.languages.heading'))
            ->modalDescription(__('product_channels.workbench.languages.description'))
            ->modalSubmitActionLabel(__('product_channels.workbench.new_products.submit'))
            ->modalSubmitAction(fn (Action $action): ?Action => $this->storeViewNames === [] ? null : $action)
            ->fillForm(fn (): array => $this->readStoreViewLanguages())
            ->schema(fn (): array => $this->storeViewNames === []
                ? [Text::make(__('product_channels.workbench.languages.none'))]
                : array_map(
                    fn (string $code): Select => Select::make($code)
                        ->label($this->storeViewNames[$code])
                        ->placeholder(__('product_channels.workbench.languages.skip'))
                        ->options($this->contentLanguages()),
                    array_keys($this->storeViewNames),
                ))
            ->action(function (array $data): void {
                $user = Auth::user();
                abort_unless($user instanceof User, 403);

                app(AdobeProductExportSetupAuthorizationService::class)->saveStoreViewLocales(
                    $user,
                    $this->resolveSyncSetupWorkspace()->id,
                    $this->accountId,
                    array_filter(array_intersect_key($data, $this->storeViewNames)),
                );

                Notification::make()->success()->title(__('product_channels.workbench.languages.saved'))->send();
            });
    }

    /** @return array<string, string> language by store view code, as saved */
    public function storeViewLanguages(): array
    {
        $user = Auth::user();

        return $user instanceof User
            ? app(AdobeProductExportSetupAuthorizationService::class)->storeViewLocales($user, $this->resolveSyncSetupWorkspace()->id, $this->accountId)
            : [];
    }

    /** @return array<string, ?string> */
    private function readStoreViewLanguages(): array
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        try {
            $views = app(AdobeProductExportSetupAuthorizationService::class)
                ->otherStoreViews($user, $this->resolveSyncSetupWorkspace()->id, $this->accountId);
        } catch (RuntimeException) {
            $views = [];
        }

        $this->storeViewNames = array_column(
            array_map(static fn (AdobeStoreView $view): array => ['code' => $view->code, 'name' => $view->name], $views),
            'name',
            'code',
        );
        $saved = $this->storeViewLanguages();
        $languages = $this->contentLanguages();
        $form = [];

        foreach ($views as $view) {
            // Until a person has saved a choice, the language of the shop itself is offered.
            $form[$view->code] = $saved === [] && isset($languages[$view->language() ?? '']) ? $view->language() : ($saved[$view->code] ?? null);
        }

        return $form;
    }

    /** @return array<string, string> */
    private function contentLanguages(): array
    {
        $enabled = app(ContentLocaleResolver::class)->enabled($this->resolveSyncSetupWorkspace());

        return array_combine($enabled, array_map(static fn (string $locale): string => __('product_channels.workbench.languages.names.'.$locale), $enabled));
    }
}
