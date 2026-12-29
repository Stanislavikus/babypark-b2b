<?php

namespace App\Filament\Pages\Ai;

use App\Enums\AiProcessVersionStatus;
use App\Models\AiProcessVersion;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\Process\ProcessSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Support\Fields\FieldDefinitionGovernance;
use App\Support\Platform\ProcessSource;
use App\Support\Workspace\WorkspaceContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * The common screen of a content process: settings on the left, the result on a product on the right, versions in the
 * history. A workspace sees its own level, the platform owner also sees the standard.
 */
abstract class ProcessPage extends Page
{
    protected const LEVEL_PLATFORM = 'platform';

    protected const LEVEL_WORKSPACE = 'workspace';

    protected static bool $shouldRegisterNavigation = false;

    #[Url]
    public string $tab = 'settings';

    #[Url]
    public string $level = self::LEVEL_WORKSPACE;

    /** @var array<string, mixed> what was read in this request; every field asks for the same rights and versions */
    protected array $read = [];

    /** @return class-string<ProcessSettings> */
    abstract protected static function settingsClass(): string;

    /** @param array<string, mixed> $settings to show on the screen */
    abstract protected function load(array $settings): void;

    /** @return array<string, mixed> settings of the screen, checked and ready to save */
    abstract protected function input(): array;

    /** @return array<string, array{active: string, edited: string}> settings that differ from the version in force */
    abstract protected function changes(): array;

    /** Other rules are in force now. */
    protected function activated(): void {}

    public static function canAccess(): bool
    {
        return ManageAi::canAccess();
    }

    public function mount(): void
    {
        $this->fillFromVersion();
    }

    public function updatedLevel(): void
    {
        $this->fillFromVersion();
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            $this->codeAction(),
            Action::make('discardDraft')
                ->label(__('ai.keywords.actions.discard'))
                ->color('gray')
                ->requiresConfirmation()
                ->visible(fn (): bool => $this->version(AiProcessVersionStatus::Draft) !== null)
                ->action(function (): void {
                    $this->versions()->discardDraft($this->user(), $this->levelWorkspace());
                    $this->fillFromVersion();
                    $this->notify('discarded');
                }),
            Action::make('saveDraft')
                ->label(__('ai.keywords.actions.save'))
                ->color('gray')
                ->action(function (): void {
                    $this->saveInput();
                    $this->notify('saved');
                }),
            Action::make('publish')
                ->label(__('ai.keywords.actions.publish'))
                ->requiresConfirmation()
                ->modalDescription(fn (): string => $this->levelWorkspace() === null
                    ? __('ai.keywords.publish_platform', ['count' => Workspace::query()->count()])
                    : __('ai.keywords.publish_workspace', ['name' => self::workspace()->name]))
                ->visible(fn (): bool => $this->changes() !== [])
                ->action(function (): void {
                    $draft = $this->saveInput();
                    $this->versions()->activate($this->user(), $this->levelWorkspace(), $draft->id);
                    $this->activated();
                    $this->fillFromVersion();
                    $this->notify('published');
                }),
        ];
    }

    /** For the platform owner only, and only to read: a mistake here must not be able to stop the server. */
    private function codeAction(): Action
    {
        return Action::make('processCode')
            ->label(__('ai.code.action'))
            ->tooltip(__('ai.code.action'))
            ->icon('heroicon-o-code-bracket')
            ->iconButton()
            ->color('gray')
            ->visible(fn (): bool => FieldDefinitionGovernance::isPlatformOwner($this->user()))
            ->slideOver()
            ->modalWidth(Width::FiveExtraLarge)
            ->modalHeading(fn (): string => __('ai.code.heading', ['process' => $this->getTitle()]))
            ->modalDescription(__('ai.code.description'))
            ->modalContent(fn (): View => view('filament.pages.ai.partials.process-code', [
                'process' => static::settingsClass()::process(),
                'files' => ProcessSource::of(static::class, static::settingsClass(), ProcessVersions::class)->files(),
                'release' => ProcessSource::release(),
                'versions' => $this->versionsInForce(),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('ai.code.close'));
    }

    /** @return list<AiProcessVersion> a version keeps only what differs from the level below, so both levels may be in force */
    private function versionsInForce(): array
    {
        $workspace = $this->levelWorkspace();

        return array_values(array_filter([
            $this->version(AiProcessVersionStatus::Active),
            $workspace === null ? null : $this->versions()->find(null, AiProcessVersionStatus::Active),
        ]));
    }

    public function activateVersionAction(): Action
    {
        return Action::make('activateVersion')
            ->label(__('ai.keywords.actions.activate'))
            ->link()
            ->requiresConfirmation()
            ->action(function (array $arguments): void {
                $this->versions()->activate($this->user(), $this->levelWorkspace(), (string) $arguments['version']);
                $this->activated();
                $this->fillFromVersion();
                $this->notify('published');
            });
    }

    /** @return array<string, string> only the levels this person may change */
    protected function levels(): array
    {
        return $this->read['levels'] ??= array_filter([
            self::LEVEL_WORKSPACE => $this->versions()->canManage($this->user(), self::workspace())
                ? __('ai.keywords.level_workspace', ['name' => self::workspace()->name]) : null,
            self::LEVEL_PLATFORM => $this->versions()->canManage($this->user(), null) ? __('ai.keywords.level_platform') : null,
        ]);
    }

    /** Null is the platform standard. The level comes from the browser, so it counts only when it is allowed. */
    protected function levelWorkspace(): ?Workspace
    {
        $level = array_key_exists($this->level, $this->levels()) ? $this->level : array_key_first($this->levels());

        return $level === self::LEVEL_PLATFORM ? null : self::workspace();
    }

    protected function version(AiProcessVersionStatus $status): ?AiProcessVersion
    {
        return $this->once('version.'.$status->value, fn (): ?AiProcessVersion => $this->versions()->find($this->levelWorkspace(), $status));
    }

    /** @return Collection<int, AiProcessVersion> */
    protected function history(): Collection
    {
        return $this->versions()->history($this->levelWorkspace());
    }

    /** @return array<string, mixed> */
    protected function active(): array
    {
        return $this->once('active', fn (): array => $this->versions()->settings($this->levelWorkspace()));
    }

    /** @return array<string, mixed> the level below the chosen one */
    protected function base(): array
    {
        return $this->once('base', fn (): array => $this->versions()->base($this->levelWorkspace()));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    protected function once(string $what, callable $read): mixed
    {
        $key = $this->level.'.'.$what;

        if (! array_key_exists($key, $this->read)) {
            $this->read[$key] = $read();
        }

        return $this->read[$key];
    }

    protected function notify(string $message): void
    {
        Notification::make()->success()->title(__('ai.keywords.notifications.'.$message))->send();
    }

    protected function versions(): ProcessVersions
    {
        return ProcessVersions::of(static::settingsClass());
    }

    protected static function workspace(): Workspace
    {
        return app(WorkspaceContext::class)->current();
    }

    protected function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    protected function fillFromVersion(): void
    {
        $this->read = [];
        $this->load($this->versions()->settings($this->levelWorkspace(), $this->version(AiProcessVersionStatus::Draft)));
    }

    protected function saveInput(): AiProcessVersion
    {
        $draft = $this->versions()->saveDraft($this->user(), $this->levelWorkspace(), $this->input());
        $this->read = [];

        return $draft;
    }
}
