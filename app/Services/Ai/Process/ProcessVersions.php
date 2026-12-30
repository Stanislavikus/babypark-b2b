<?php

namespace App\Services\Ai\Process;

use App\Enums\AiProcessVersionStatus;
use App\Models\AiProcessVersion;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\AiConnectionService;
use App\Support\Platform\PlatformAdminAuthorization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Versions of a content process on two levels: the platform standard (no workspace) and a workspace. A version keeps
 * only the settings that differ from the level below, in this order: built-in, platform, workspace.
 */
final class ProcessVersions
{
    /** @param class-string<ProcessSettings> $settings */
    private function __construct(private readonly string $settings, private readonly AiConnectionService $access) {}

    /** @param class-string<ProcessSettings> $settings */
    public static function of(string $settings): self
    {
        return new self($settings, app(AiConnectionService::class));
    }

    public function canManage(User $user, ?Workspace $workspace): bool
    {
        return $workspace === null
            ? PlatformAdminAuthorization::canManage($user)
            : $this->access->canManage($user, $workspace);
    }

    /**
     * Settings in force, or as they would be with the given version.
     *
     * @return array<string, mixed>
     */
    public function settings(?Workspace $workspace, ?AiProcessVersion $version = null): array
    {
        $version ??= $this->find($workspace, AiProcessVersionStatus::Active);

        return [...$this->base($workspace), ...$this->allowed($workspace, $version->settings ?? [])];
    }

    /**
     * The level below: what applies when this level changes nothing.
     *
     * @return array<string, mixed>
     */
    public function base(?Workspace $workspace): array
    {
        return $workspace === null ? $this->settings::defaults() : $this->settings(null);
    }

    public function find(?Workspace $workspace, AiProcessVersionStatus $status): ?AiProcessVersion
    {
        return AiProcessVersion::ownedBy($workspace, $this->settings::process())->where('status', $status)->latest('version')->first();
    }

    /** @return Collection<int, AiProcessVersion> */
    public function history(?Workspace $workspace): Collection
    {
        return AiProcessVersion::ownedBy($workspace, $this->settings::process())->with(['creator', 'publisher'])->latest('version')->get();
    }

    /** @param array<string, mixed> $input */
    public function saveDraft(User $user, ?Workspace $workspace, array $input): AiProcessVersion
    {
        $this->authorize($user, $workspace);

        return $this->locked($workspace, function (Collection $versions) use ($user, $workspace, $input): AiProcessVersion {
            // Settings the workspace may not change keep the value of the standard, whatever the browser sends.
            $settings = $this->settings::normalize([...$this->base($workspace), ...$this->allowed($workspace, $input)]);
            // MySQL returns the keys of a stored object in its own order, so both sides are brought to one shape.
            $base = $this->settings::normalize($this->base($workspace));
            $changed = array_filter(
                $settings,
                static fn (mixed $value, string $key): bool => $value !== $base[$key],
                ARRAY_FILTER_USE_BOTH,
            );
            $draft = $versions->firstWhere('status', AiProcessVersionStatus::Draft) ?? new AiProcessVersion([
                'workspace_id' => $workspace?->id,
                'process' => $this->settings::process(),
                'version' => (int) $versions->max('version') + 1,
                'status' => AiProcessVersionStatus::Draft,
            ]);
            $draft->fill(['settings' => $changed, 'created_by' => $user->id])->save();

            return $draft;
        });
    }

    /** Puts a draft or an archived version of this level in force; the one in force moves to the archive. */
    public function activate(User $user, ?Workspace $workspace, string $versionId): void
    {
        $this->authorize($user, $workspace);

        $this->locked($workspace, function (Collection $versions) use ($user, $versionId): void {
            $version = $versions->findOrFail($versionId);

            if ($version->status === AiProcessVersionStatus::Active) {
                return;
            }

            $versions->firstWhere('status', AiProcessVersionStatus::Active)?->update(['status' => AiProcessVersionStatus::Archived]);
            $version->update([
                'status' => AiProcessVersionStatus::Active,
                'published_by' => $user->id,
                'published_at' => now(),
            ]);
        });
    }

    /**
     * One answer of a person goes in force at once, in a version of its own. An unfinished draft gets the same answer and stays a draft.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    public function amend(User $user, Workspace $workspace, callable $change): void
    {
        $this->authorize($user, $workspace);

        $this->locked($workspace, function (Collection $versions) use ($user, $workspace, $change): void {
            $base = $this->base($workspace);
            $own = fn (?AiProcessVersion $version): array => array_filter(
                $this->allowed($workspace, $this->settings::normalize($change([...$base, ...$this->allowed($workspace, $version->settings ?? [])]))),
                static fn (mixed $value, string $key): bool => $value !== $base[$key],
                ARRAY_FILTER_USE_BOTH,
            );
            $active = $versions->firstWhere('status', AiProcessVersionStatus::Active);
            $active?->update(['status' => AiProcessVersionStatus::Archived]);
            AiProcessVersion::query()->create([
                'workspace_id' => $workspace->id,
                'process' => $this->settings::process(),
                'version' => (int) $versions->max('version') + 1,
                'status' => AiProcessVersionStatus::Active,
                'settings' => $own($active),
                'created_by' => $user->id,
                'published_by' => $user->id,
                'published_at' => now(),
            ]);
            $draft = $versions->firstWhere('status', AiProcessVersionStatus::Draft);
            $draft?->update(['settings' => $own($draft)]);
        });
    }

    public function discardDraft(User $user, ?Workspace $workspace): void
    {
        $this->authorize($user, $workspace);
        AiProcessVersion::ownedBy($workspace, $this->settings::process())->where('status', AiProcessVersionStatus::Draft)->delete();
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function allowed(?Workspace $workspace, array $settings): array
    {
        return array_diff_key(
            array_intersect_key($settings, $this->settings::defaults()),
            $workspace === null ? [] : array_flip($this->settings::platformOnly()),
        );
    }

    /**
     * @template T
     *
     * @param  callable(Collection<int, AiProcessVersion>): T  $change
     * @return T
     */
    private function locked(?Workspace $workspace, callable $change): mixed
    {
        // The unique slot index is the last word if two first drafts are created at once.
        return DB::transaction(fn (): mixed => $change(
            AiProcessVersion::ownedBy($workspace, $this->settings::process())->lockForUpdate()->get(),
        ), 3);
    }

    private function authorize(User $user, ?Workspace $workspace): void
    {
        if (! $this->canManage($user, $workspace)) {
            throw new AuthorizationException;
        }
    }
}
