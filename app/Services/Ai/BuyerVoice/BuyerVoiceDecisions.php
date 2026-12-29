<?php

namespace App\Services\Ai\BuyerVoice;

use App\Enums\BuyerVoiceStatus;
use App\Models\BuyerVoiceDecision;
use App\Models\BuyerVoiceQuestions;
use App\Models\User;
use App\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What people decide about statements and questions. One decision about a topic holds for every product now and later; a
 * decision about one statement holds for its model, about one question for its product.
 */
final class BuyerVoiceDecisions
{
    /** The subject of a decision in words. */
    public static function topicLabel(string $subject): string
    {
        [$kind, $name] = explode(':', $subject, 2) + [1 => ''];

        return $kind === 'topic' ? __('buyer_voice.topic.'.$name) : __('buyer_voice.topic.word', ['word' => $name]);
    }

    /** Never show anything about this topic, or ask again. */
    public function hideTopic(Workspace $workspace, string $process, string $subject, bool $isHidden, User $actor): void
    {
        $isHidden
            ? $this->save($workspace, $process, '', $subject, ['is_shown' => false], $actor)
            : BuyerVoiceDecision::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('process', $process)->where('model_key', '')->where('subject', $subject)->delete();
        $this->makeStale($workspace);
    }

    /**
     * @param  array<string, mixed>  $statement  of a `ReviewSummary`
     * @param  array{texts: array<string, string>, short: array<string, string>}|null  $texts  words of the person, null keeps those saved before
     */
    public function decideStatement(Workspace $workspace, string $modelKey, array $statement, bool $isShown, User $actor, ?array $texts = null): void
    {
        // The decision may stand under the words of an earlier analysis.
        $this->deleteStatement($statement);
        $this->save($workspace, ReviewSettings::PROCESS, $modelKey, $statement['key'], [
            'is_shown' => $isShown,
            'quotes' => $statement['quotes'],
            'texts' => array_filter($texts ?? $statement['written']) ?: null,
        ], $actor);
        $this->makeStale($workspace, $modelKey);
    }

    /**
     * Back to the rules of the shop.
     *
     * @param  array<string, mixed>  $statement  of a `ReviewSummary`
     */
    public function forgetStatement(Workspace $workspace, string $modelKey, array $statement): void
    {
        $this->deleteStatement($statement);
        $this->makeStale($workspace, $modelKey);
    }

    /** The person has seen the new analysis: decisions about statements that are gone are not needed any more. */
    public function forgetLost(ReviewSummary $summary): void
    {
        foreach ($summary->lost as $decision) {
            $decision->delete();
        }
    }

    /**
     * Changes one question of one product.
     *
     * @param  array{is_hidden?: bool, is_shown?: bool, question?: array<string, string>, answer?: array<string, string>, values?: array<string, array<string, string>>}  $change  answers and the values they stand on by language
     */
    public function changeQuestion(BuyerVoiceQuestions $work, string $key, array $change): void
    {
        $this->change($work, static function (array $edits) use ($key, $change): array {
            foreach ($edits['own'] ?? [] as $place => $own) {
                if ($own['key'] === $key) {
                    $edits['own'][$place] = [...$own, ...array_intersect_key($change, ['question' => true, 'answer' => true, 'is_hidden' => true])];

                    return $edits;
                }
            }
            $edits['items'][$key] = [...$edits['items'][$key] ?? [], ...$change];

            return $edits;
        });
    }

    /**
     * @param  array<string, string>  $question
     * @param  array<string, string>  $answer  empty: the next analysis looks for a characteristic that answers it
     */
    public function addQuestion(Workspace $workspace, int $productId, array $question, array $answer): void
    {
        $work = BuyerVoiceQuestions::withoutWorkspaceScope()->createOrFirst(['workspace_id' => $workspace->id, 'product_id' => $productId]);
        $this->change($work, static function (array $edits) use ($question, $answer): array {
            $edits['own'][] = ['key' => 'own:'.Str::lower(Str::random(12)), 'question' => $question, 'answer' => $answer];

            return $edits;
        });
    }

    /** Only a question the staff has written itself: the analysis would ask another one again. */
    public function deleteQuestion(BuyerVoiceQuestions $work, string $key): void
    {
        $this->change($work, static fn (array $edits): array => [
            ...$edits,
            'own' => array_values(array_filter($edits['own'] ?? [], static fn (array $own): bool => $own['key'] !== $key)),
        ]);
    }

    /** @param list<string> $keys  all questions in the wanted order */
    public function orderQuestions(BuyerVoiceQuestions $work, array $keys): void
    {
        $this->change($work, static fn (array $edits): array => [...$edits, 'order' => $keys]);
    }

    /**
     * What a person has found in one prepared result.
     *
     * @param  list<string>  $errors  keys of wrong statements or answers
     * @param  list<string>  $safety  keys of those about safety that nobody has marked
     */
    public function check(ReviewSummary|ProductQuestions $result, array $errors, array $safety): void
    {
        $known = self::checkOf($result);
        $marks = static fn (array $keys): array => array_values(array_intersect_key(self::prepared($result), array_flip($keys)));
        $this->saveCheck($result, [
            'seen' => array_values(array_unique([...$known['seen'], ...array_values(self::prepared($result))])),
            'errors' => array_values(array_unique([...$known['errors'], ...$marks($errors)])),
            'safety' => array_values(array_unique([...$known['safety'], ...$marks($safety)])),
        ]);
    }

    /** A mistake found later, in the card: it counts at once, so the automation can stop. */
    public function reportError(ReviewSummary|ProductQuestions $result, string $key): void
    {
        $known = self::checkOf($result);
        $mark = self::prepared($result)[$key] ?? null;
        if ($mark !== null) {
            $this->saveCheck($result, [
                ...$known,
                'seen' => array_values(array_unique([...$known['seen'], $mark])),
                'errors' => array_values(array_unique([...$known['errors'], $mark])),
            ]);
        }
    }

    /** @return array<string, string> what nobody has looked at in this wording, by key */
    public static function unseen(ReviewSummary|ProductQuestions $result): array
    {
        return array_diff(self::prepared($result), self::checkOf($result)['seen']);
    }

    /** @return array{seen: list<string>, errors: list<string>, safety: list<string>} */
    private static function checkOf(ReviewSummary|ProductQuestions $result): array
    {
        return (($result instanceof ReviewSummary ? $result->insight : $result->work)->checked ?? []) + ['seen' => [], 'errors' => [], 'safety' => []];
    }

    /** @return array<string, string> marks of what the platform has written itself and wants to show or to ask about, by key */
    public static function prepared(ReviewSummary|ProductQuestions $result): array
    {
        $items = array_filter(
            [...$result->having(BuyerVoiceStatus::Shown), ...$result->having(BuyerVoiceStatus::Asks)],
            static fn (array $item): bool => ! $item['is_edited'],
        );

        // A new value of a characteristic needs no new check, other words or another characteristic do.
        return array_column(array_map(static fn (array $item): array => [
            'key' => $item['key'],
            'mark' => substr(hash('sha256', json_encode($result instanceof ReviewSummary ? [$item['key'], $item['wording'], $item['is_safety']] : [$item['key'], $item['wording'], $item['codes'], $item['is_safety'], $result->settings->fullSentence], JSON_THROW_ON_ERROR)), 0, 16),
        ], $items), 'mark', 'key');
    }

    /** Texts of these products are looked through again in a few minutes. */
    public function makeStale(Workspace $workspace, ?string $modelKey = null): void
    {
        BuyerVoiceQuestions::withoutWorkspaceScope()->where('workspace_id', $workspace->id)
            ->when($modelKey !== null, static fn ($query) => $query->where('model_key', $modelKey))->update(['is_stale' => true]);
    }

    /** @param array{seen: list<string>, errors: list<string>, safety: list<string>} $check */
    private function saveCheck(ReviewSummary|ProductQuestions $result, array $check): void
    {
        ($result instanceof ReviewSummary ? $result->insight : $result->work)->update(['checked' => $check]);
    }

    /** @param array<string, mixed> $statement */
    private function deleteStatement(array $statement): void
    {
        BuyerVoiceDecision::withoutWorkspaceScope()->whereKey($statement['decision'])->delete();
    }

    /** @param array<string, mixed> $values */
    private function save(Workspace $workspace, string $process, string $modelKey, string $subject, array $values, User $actor): void
    {
        BuyerVoiceDecision::withoutWorkspaceScope()->updateOrCreate(
            ['workspace_id' => $workspace->id, 'process' => $process, 'model_key' => $modelKey, 'subject' => mb_substr($subject, 0, 120)],
            [...$values, 'decided_by_user_id' => $actor->id],
        );
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $change */
    private function change(BuyerVoiceQuestions $work, Closure $change): void
    {
        DB::transaction(static function () use ($work, $change): void {
            $row = BuyerVoiceQuestions::withoutWorkspaceScope()->whereKey($work->getKey())->lockForUpdate()->firstOrFail();
            $row->update(['edits' => $change($row->edits ?? []), 'is_stale' => true]);
            $work->refresh();
        });
    }
}
