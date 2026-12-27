<?php

namespace App\Filament\Resources\BrandResource\Pages;

use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Support\BrandLookupUi;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Catalog\BrandManager;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Services\Catalog\Brands\BrandProposals;
use App\Services\Media\OriginalImageIngestService;
use App\Support\Media\Exceptions\MediaIngestException;
use App\Support\Media\MediaSaveNotice;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Throwable;

class EditBrand extends EditRecord
{
    protected static string $resource = BrandResource::class;

    protected ?bool $hasUnsavedDataChangesAlert = true;

    public ?string $logoPostSaveNotice = null;

    /** @var array<string, string> found values that stand in the form and are not saved yet */
    #[Locked]
    public array $proposed = [];

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->proposed = BrandProposals::values($this->record, BrandProposals::of($this->record));

        return [...$data, ...$this->proposed];
    }

    /** The search ends while the page is open, or an address was decided in the table below. */
    #[On('brand-lookup-changed')]
    public function showFound(): void
    {
        $this->record->refresh();
        $open = BrandProposals::values($this->record, BrandProposals::of($this->record));
        foreach (array_diff_key($this->proposed, $open) as $field => $value) {
            if (($this->data[$field] ?? null) === $value) {
                $this->data[$field] = $this->record->{$field};
            }
            unset($this->proposed[$field]);
        }
        foreach ($open as $field => $value) {
            // What a person has typed in the meantime stays.
            if (! isset($this->proposed[$field]) && blank($this->data[$field] ?? null)) {
                $this->data[$field] = $value;
                $this->proposed[$field] = $value;
            }
        }
        $this->dispatch('brand-sources-changed');
    }

    public function startLookup(): void
    {
        app(BrandLookupService::class)->start($this->actor(), app(WorkspaceContext::class)->current(), [$this->record]);
    }

    public function acceptFound(): void
    {
        $this->record = app(BrandLookupService::class)->accept($this->actor(), app(WorkspaceContext::class)->current(), $this->record);
        foreach (array_keys($this->proposed) as $field) {
            $this->data[$field] = $this->record->{$field};
        }
        $this->proposed = [];
        $this->dispatch('brand-sources-changed');
        Notification::make()->title(__('brand_card.accepted'))->success()->send();
    }

    public function refuseFound(): void
    {
        app(BrandLookupService::class)->refuse($this->actor(), app(WorkspaceContext::class)->current(), $this->record, $this->proposed);
        foreach ($this->proposed as $field => $value) {
            if (($this->data[$field] ?? null) === $value) {
                $this->data[$field] = $this->record->{$field};
            }
        }
        $this->proposed = [];
        $this->dispatch('brand-sources-changed');
    }

    public function chooseFoundLogo(string $id): void
    {
        try {
            $assetId = app(BrandLookupService::class)->takeLogo($this->actor(), app(WorkspaceContext::class)->current(), $this->record, $id);
        } catch (MediaIngestException|ValidationException $exception) {
            Notification::make()->title(__('brand_card.logo_failed'))->body($exception->getMessage())->danger()->send();

            return;
        }
        if ($assetId !== null) {
            $this->logoPostSaveNotice = null;
            data_set($this->data, 'logo_upload', null);
            data_set($this->data, 'logo_media_asset_id', $assetId);
        }
    }

    public function refuseFoundLogos(): void
    {
        foreach (BrandProposals::logos($this->record, BrandProposals::of($this->record)) as $logo) {
            app(BrandLookupService::class)->refuse($this->actor(), app(WorkspaceContext::class)->current(), $this->record, ['logo' => $logo['id']]);
        }
    }

    private function actor(): User
    {
        $actor = auth()->user();

        return $actor instanceof User ? $actor : throw new AuthorizationException('This action is unauthorized.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('find_brand_data')
                ->label(__('brand_card.find'))
                ->icon('heroicon-o-sparkles')
                ->color('gray')
                ->disabled(fn (): bool => BrandProposals::of($this->record)?->state->isWorking() ?? false)
                ->requiresConfirmation()
                ->modalHeading(__('brand_card.find'))
                ->modalDescription(static fn (): string => BrandLookupUi::price(1))
                ->action(fn () => $this->startLookup()),
            Action::make('close_page')
                ->label('Закрити')
                ->icon('heroicon-o-x-mark')
                ->color('gray')
                ->requiresConfirmation(fn (): bool => $this->hasUnsavedBrandChanges())
                ->modalHidden(fn (): bool => ! $this->hasUnsavedBrandChanges())
                ->modalHeading('Закрити без збереження?')
                ->modalDescription('Незбережені зміни бренду буде втрачено.')
                ->modalSubmitActionLabel('Закрити')
                ->action(function (): mixed {
                    $this->rememberData();

                    return $this->closeCurrentTab(BrandResource::getUrl('index'));
                }),
        ];
    }

    private function hasUnsavedBrandChanges(): bool
    {
        if ($this->logoUpload(data_get($this->data, 'logo_upload')) instanceof UploadedFile) {
            return true;
        }

        $name = trim((string) data_get($this->data, 'name', ''));
        $description = filled(data_get($this->data, 'short_description'))
            ? trim((string) data_get($this->data, 'short_description'))
            : null;
        $logoId = filled(data_get($this->data, 'logo_media_asset_id'))
            ? (string) data_get($this->data, 'logo_media_asset_id')
            : null;
        $isActive = (bool) data_get($this->data, 'is_active', false);

        return $name !== trim((string) $this->record->name)
            || $description !== (filled($this->record->short_description) ? trim((string) $this->record->short_description) : null)
            || $this->isChanged('country_code')
            || $this->isChanged('website_url')
            || $logoId !== ($this->record->logo_media_asset_id ? (string) $this->record->logo_media_asset_id : null)
            || $isActive !== (bool) $this->record->is_active;
    }

    /** A found value that nobody has touched is no change of a person. */
    private function isChanged(string $field): bool
    {
        $value = trim((string) data_get($this->data, $field, ''));

        return $value !== trim((string) ($this->record->{$field} ?? $this->proposed[$field] ?? ''));
    }

    private function closeCurrentTab(string $fallbackUrl): null
    {
        $fallback = Js::from($fallbackUrl);
        $refreshKey = Js::from(BrandResource::LIST_REFRESH_STORAGE_KEY);

        $this->unmountAction();
        $this->js("(() => { try { \$wire.savedDataHash = window.jsMd5(JSON.stringify(\$wire.data).split(String.fromCharCode(92)).join('')); } catch (e) {} try { localStorage.setItem({$refreshKey}, String(Date.now()) + ':' + String(Math.random())); } catch (e) {} window.close(); setTimeout(() => { if (! window.closed) { window.location.href = {$fallback}; } }, 100); })();");

        return null;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();

        if (! $actor instanceof User) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $workspace = app(WorkspaceContext::class)->current();
        $this->logoPostSaveNotice = null;
        $previousLogoId = $record->logo_media_asset_id ? (string) $record->logo_media_asset_id : null;
        $previousOtherFields = [
            'name' => trim((string) $record->name),
            'description' => filled($record->short_description) ? trim((string) $record->short_description) : null,
            'is_active' => (bool) $record->is_active,
            'country_code' => $record->country_code,
            'website_url' => $record->website_url,
        ];
        $upload = $this->logoUpload($data['logo_upload'] ?? null);
        $imageIngest = app(OriginalImageIngestService::class);
        $prepared = null;

        if ($upload instanceof UploadedFile) {
            try {
                $prepared = $imageIngest->prepare($upload);
            } catch (MediaIngestException $exception) {
                throw ValidationException::withMessages([
                    'data.logo_upload' => $exception->getMessage(),
                ]);
            }
        }

        $storedPaths = [];
        $reusedExistingAsset = false;

        try {
            $updatedRecord = DB::transaction(function () use (
                $actor,
                $workspace,
                $record,
                $data,
                $prepared,
                $imageIngest,
                &$storedPaths,
                &$reusedExistingAsset,
            ): Model {
                if ($prepared !== null) {
                    $lockedWorkspace = Workspace::query()
                        ->whereKey($workspace->id)
                        ->lockForUpdate()
                        ->firstOrFail();

                    $ingested = $imageIngest->ingestPrepared($actor, $lockedWorkspace, $prepared);
                    $data['logo_media_asset_id'] = (string) $ingested->asset->id;
                    $reusedExistingAsset = $ingested->newStoredPath === null;

                    if ($ingested->newStoredPath !== null) {
                        $storedPaths[] = $ingested->newStoredPath;
                    }
                }

                unset($data['logo_upload']);

                return app(BrandManager::class)->update(
                    $actor,
                    $workspace,
                    $record,
                    $data,
                );
            });

            $record->setRawAttributes($updatedRecord->getAttributes(), true);
            $record->unsetRelations();
            $this->record = $record;
            $this->settleFound($actor, $workspace);
            data_set($this->data, 'logo_media_asset_id', $record->logo_media_asset_id ? (string) $record->logo_media_asset_id : null);
            data_set($this->data, 'logo_upload', null);

            if ($prepared !== null && $reusedExistingAsset) {
                $newLogoId = $record->logo_media_asset_id ? (string) $record->logo_media_asset_id : null;
                $otherChangesSaved = $previousOtherFields !== [
                    'name' => trim((string) $record->name),
                    'description' => filled($record->short_description) ? trim((string) $record->short_description) : null,
                    'is_active' => (bool) $record->is_active,
                    'country_code' => $record->country_code,
                    'website_url' => $record->website_url,
                ];

                $this->logoPostSaveNotice = $newLogoId === $previousLogoId
                    ? MediaSaveNotice::unchanged($otherChangesSaved)
                    : MediaSaveNotice::reused();
            }

            return $record;
        } catch (Throwable $exception) {
            foreach ($storedPaths as $storedPath) {
                Storage::disk($storedPath['disk'])->delete($storedPath['path']);
            }

            if ($exception instanceof MediaIngestException) {
                throw ValidationException::withMessages([
                    'data.logo_upload' => $exception->getMessage(),
                ]);
            }

            throw $exception;
        }
    }

    /** The form showed the found values; one that was changed or cleared before saving is refused. */
    private function settleFound(User $actor, Workspace $workspace): void
    {
        $refused = array_filter($this->proposed, fn (string $value, string $field): bool => $this->record->{$field} !== $value, ARRAY_FILTER_USE_BOTH);
        app(BrandLookupService::class)->refuse($actor, $workspace, $this->record, $refused);
        $this->proposed = [];
        data_set($this->data, 'website_url', $this->record->website_url);
        $this->dispatch('brand-sources-changed');
    }

    protected function getSavedNotification(): ?Notification
    {
        return null;
    }

    protected function getRedirectUrl(): ?string
    {
        return null;
    }

    private function logoUpload(mixed $state): ?UploadedFile
    {
        if ($state instanceof UploadedFile) {
            return $state;
        }

        if (is_array($state)) {
            foreach ($state as $candidate) {
                if ($candidate instanceof UploadedFile) {
                    return $candidate;
                }
            }
        }

        return null;
    }
}
