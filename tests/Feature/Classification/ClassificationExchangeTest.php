<?php

namespace Tests\Feature\Classification;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\ClassificationConnection;
use App\Models\ClassificationDelivery;
use App\Models\ClassificationLink;
use App\Models\ClassificationReceiver;
use App\Models\Product;
use App\Models\ProductCategoryVersion;
use App\Models\SourceRecord;
use App\Models\User;
use App\Services\Catalog\CategoryTreeMutationService;
use App\Services\Catalog\Classification\CategoryDecision;
use App\Services\Catalog\Classification\CategoryRules;
use App\Services\Catalog\Classification\CategorySource;
use App\Services\Classification\ClassificationDispatcher;
use App\Services\Classification\ClassificationLinks;
use App\Services\Classification\ClassificationMessage;
use App\Services\Classification\ClassificationReceivers;
use App\Services\Classification\ClassificationReconciler;
use App\Services\Classification\DeliveryStatus;
use App\Services\Classification\ReceiverStatus;
use App\Services\Classification\Unsendable;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Ai\AiTestCase;
use Tests\Support\Classification\JsonSchema;
use Tests\Support\Classification\ReceiverDouble;
use Tests\Support\CreatesOdooWriteReadyFixtures;

/** A tool shop and an imitation of the receiver. Nothing leaves this process. */
final class ClassificationExchangeTest extends AiTestCase
{
    use CreatesOdooWriteReadyFixtures;

    private User $actor;

    private ReceiverDouble $odoo;

    private ClassificationReceiver $receiver;

    /** @var array<string, Category> */
    private array $categories = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['classification.sending' => true]);
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS, WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->actingAs($this->actor);
        $this->odoo = new ReceiverDouble;
        $this->app->instance(ConnectorHttpTransport::class, $this->odoo);
        foreach (['А' => 'Дрилі', 'Б' => 'Пилки'] as $key => $name) {
            $this->categories[$key] = $this->tree()->create($this->actor, $this->workspace, ['name' => $name]);
        }
        $source = $this->createOdooWriteReadySource([])['source'];
        $this->receiver = $this->receivers()->giveAccess($this->actor, $source, 'key');
        $this->odoo->connectionId = (string) $this->receiver->connection->id;
    }

    private function tree(): CategoryTreeMutationService
    {
        return app(CategoryTreeMutationService::class);
    }

    private function receivers(): ClassificationReceivers
    {
        return app(ClassificationReceivers::class);
    }

    private function product(?string $category = 'А', int $card = 1001): Product
    {
        $product = new Product(['workspace_id' => $this->workspace->id, 'sku' => 'S'.$card, 'name' => 'Дриль', 'category_id' => $category === null ? null : $this->categories[$category]->id, 'is_active' => true]);
        $product->decideCategory(CategoryDecision::byPerson($this->actor, 'card'))->save();
        $this->linkProductToOdooTemplate($this->receiver->dataSource, $product, $card);

        return $product;
    }

    private function link(Product $product): ClassificationLink
    {
        $this->assertSame(1, app(ClassificationLinks::class)->open($this->actor, $this->receiver, [$product->id])['opened']);
        $link = ClassificationLink::query()->where('product_id', $product->id)->where('is_open', true)->sole();
        $this->odoo->pairs[$link->id] = $link->template_id;

        return $link;
    }

    private function choose(Product $product, string $category): void
    {
        $product->refresh()->decideCategory(CategoryDecision::byPerson($this->actor, 'card'))->update(['category_id' => $this->categories[$category]->id]);
    }

    private function on(): void
    {
        $this->receivers()->switchOn($this->actor, $this->receiver->refresh());
    }

    private function run_(): int
    {
        return app(ClassificationDispatcher::class)->run($this->receiver->refresh());
    }

    /** @return list<string> method and version of every request the imitation has seen */
    private function seen(): array
    {
        return array_map(static function (array $row): string {
            $body = json_decode($row['body'], true);

            return isset($body['tree_version']) ? 'tree '.$body['tree_version'] : 'link '.$body['assignment_version'];
        }, $this->odoo->log);
    }

    private function delivery(ClassificationLink|string $stream, int $version): ClassificationDelivery
    {
        return ClassificationDelivery::query()->where('stream', is_string($stream) ? $stream : $stream->id)->where('version', $version)->latest('created_at')->firstOrFail();
    }

    #[Test]
    public function nothing_is_sent_until_both_locks_are_open_and_every_change_waits_in_the_queue(): void
    {
        $link = $this->link($product = $this->product());
        $this->choose($product, 'Б');
        $this->assertSame(0, $this->run_());

        $this->on();
        config(['classification.sending' => false]);
        $this->assertSame(0, $this->run_());
        $this->assertSame([], $this->odoo->log);

        config(['classification.sending' => true]);
        $this->assertSame([DeliveryStatus::Superseded, DeliveryStatus::Waiting], [$this->delivery($link, 1)->status, $this->delivery($link, 2)->status]);
        $this->assertSame(2, $this->run_());
        $this->assertSame(['tree 2', 'link 2'], $this->seen());
    }

    #[Test]
    public function every_kind_of_fact_fits_the_agreed_scheme(): void
    {
        $rule = app(CategoryRules::class)->current((string) $this->workspace->id, 'type:drill', ['category' => 1]);
        $ruled = CategoryDecision::byPerson($this->actor, 'review', CategorySource::Rule, $rule);
        $decisions = [
            'person verified' => CategoryDecision::byPerson($this->actor, 'card'),
            'person unverified' => CategoryDecision::unchecked($this->actor, 'undo'),
            'rule unverified' => CategoryDecision::byRule($rule, 'preparation', $this->actor),
            'rule verified' => $ruled,
            'source unverified' => CategoryDecision::fromSource('import'),
            'seed unverified' => CategoryDecision::seed(),
            'unknown unverified' => CategoryDecision::unknown(),
            'rule revoked' => CategoryDecision::revoked($this->actor, $ruled->source, $rule),
        ];
        $link = $this->link($product = $this->product(null));
        $this->on();
        foreach ($decisions as $decision) {
            $product->refresh()->decideCategory($decision)->update(['category_id' => $this->categories['А']->id]);
        }
        $product->refresh()->decideCategory(CategoryDecision::byPerson($this->actor, 'card'))->update(['category_id' => null]);
        $this->run_();

        $sent = array_values(array_filter($this->odoo->log, static fn (array $row): bool => $row['method'] === 'receive_assignment'));
        $said = array_map(static function (array $row): string {
            $body = json_decode($row['body'], true);

            return $body['operation'].' '.$body['source'].' '.$body['verification']['state'];
        }, $sent);
        $this->assertSame(['unclassified unknown unverified', ...array_map(static fn (string $name): string => 'set '.$name, array_keys($decisions)), 'unassign person not_applicable'], $said);
        foreach ($this->odoo->log as $row) {
            $this->assertTrue(JsonSchema::accepts($row['method'] === 'receive_tree' ? 'tree' : 'assignment', $row['body']), $row['body']);
            $this->assertStringNotContainsString($this->actor->email, $row['body']);
        }
        $this->assertSame(DeliveryStatus::Received, $this->delivery($link, 10)->status);
    }

    #[Test]
    public function a_lost_answer_is_asked_for_again_with_the_same_bytes_and_later_changes_wait_for_it(): void
    {
        $link = $this->link($product = $this->product());
        $this->on();
        $this->run_();
        // А1 is confirmed, Б2 arrives but its answer is lost, А3 follows.
        $this->choose($product, 'Б');
        $this->odoo->next = ['lost after'];
        $this->run_();
        $this->choose($product, 'А');
        $this->assertSame([0, 2], [$this->run_(), $this->odoo->facts[$link->id]['assignment_version']]);

        $this->travel(61)->seconds();
        $this->run_();
        [, , $first, $again, $last] = $this->odoo->log;
        $this->assertSame($first['body'], $again['body']);
        $this->assertSame(3, json_decode($last['body'], true)['assignment_version']);
        $this->assertSame([DeliveryStatus::Received, DeliveryStatus::Received], [$this->delivery($link, 2)->status, $this->delivery($link, 3)->status]);
        $this->assertSame($this->categories['А']->public_id, $this->odoo->facts[$link->id]['category_id']);
    }

    #[Test]
    public function after_a_pause_the_last_state_goes_and_the_history_keeps_what_was_between(): void
    {
        $link = $this->link($product = $this->product());
        $this->on();
        $this->run_();
        $this->receiver->connection->update(['reconciled_at' => now()]);
        $this->receivers()->switchOff($this->actor, $this->receiver);
        $this->choose($product, 'Б');
        $this->choose($product, 'А');
        $this->assertSame(0, $this->run_());

        $this->on();
        $this->run_();
        $this->assertSame(['tree 2', 'link 1', 'link 3'], $this->seen());
        $this->assertSame(['superseded', 'paused'], [$this->delivery($link, 2)->status->value, $this->delivery($link, 2)->reason]);
        $this->assertSame([1, 2, 3], ProductCategoryVersion::query()->where('product_id', $product->id)->orderBy('version')->pluck('version')->all());
        // The receiver sees a gap, so the sides have to be compared again.
        $this->assertNull($this->receiver->connection()->first()->reconciled_at);
    }

    #[Test]
    public function the_tree_goes_before_the_products_that_need_it_and_changes_no_version_of_a_product(): void
    {
        $link = $this->link($product = $this->product());
        $this->on();
        $this->run_();
        $this->tree()->setActive($this->actor, $this->workspace, $this->categories['А'], false);
        $this->assertSame(1, $product->refresh()->category_version);

        $this->categories['В'] = $this->tree()->create($this->actor, $this->workspace, ['name' => 'Рівні']);
        $this->choose($product, 'В');
        $this->odoo->next = [500];
        $this->run_();
        // Tree 3 has no answer yet, so neither tree 4 nor the product that needs it may go.
        $this->assertSame(['tree 2', 'link 1', 'tree 3'], $this->seen());

        $this->travel(8)->hours();
        $this->run_();
        $this->assertSame(['tree 3', 'tree 4', 'link 2'], array_slice($this->seen(), 3));
        $this->assertSame(4, $this->odoo->facts[$link->id]['required_tree_version']);
        $this->assertFalse(array_column($this->odoo->tree['categories'], 'active', 'id')[$this->categories['А']->public_id]);
    }

    #[Test]
    public function a_hint_about_the_tree_is_followed_only_when_the_tree_was_not_sent(): void
    {
        $link = $this->link($this->product());
        $this->on();
        $this->odoo->next = [static fn (string $answer): string => $answer, static fn (string $answer): string => json_encode([...json_decode($answer, true), 'need_tree_version' => 2])];
        $this->run_();
        $this->assertSame(0, $this->run_());
        $this->assertSame([DeliveryStatus::Received, 2], [$this->delivery($link, 1)->status, $this->delivery($link, 1)->receipt['need_tree_version']]);
        $this->assertCount(2, $this->odoo->log);
    }

    /** @return array<string, array{0: \Closure(string): string}> */
    public static function answersThatConfirmNothing(): array
    {
        $with = static fn (array $change): \Closure => static fn (string $answer): string => json_encode([...json_decode($answer, true), ...$change]);

        return [
            'empty' => [static fn (): string => ''],
            'not json' => [static fn (): string => '<html>'],
            'another request' => [$with(['request_id' => '11111111-1111-4111-8111-111111111111'])],
            'another receiver' => [$with(['receiver_id' => '11111111-1111-4111-8111-111111111111'])],
            'another version' => [$with(['assignment_version' => 2])],
            'a number as text' => [$with(['assignment_version' => '1'])],
            'an unknown field' => [$with(['price' => 1])],
            'an unknown status' => [$with(['status' => 'applied'])],
            'a conflict without a reason' => [$with(['status' => 'conflict'])],
            'a version that is not later' => [$with(['status' => 'rejected_stale', 'current_version' => 1])],
            'a repeated key' => [static fn (string $answer): string => str_replace('"status"', '"status":"conflict","status"', $answer)],
            'too long' => [static fn (string $answer): string => $answer.str_repeat(' ', 8193)],
        ];
    }

    /** @param \Closure(string): string $change */
    #[Test]
    #[DataProvider('answersThatConfirmNothing')]
    public function an_answer_that_is_not_about_this_request_confirms_nothing(\Closure $change): void
    {
        $link = $this->link($this->product());
        $this->on();
        $this->odoo->next = [static fn (string $answer): string => $answer, $change];
        $this->run_();
        $this->assertSame([DeliveryStatus::Waiting, 'bad_receipt', null], [$this->delivery($link, 1)->status, $this->delivery($link, 1)->reason, $this->delivery($link, 1)->receipt]);

        $this->travel(61)->seconds();
        $this->run_();
        $this->assertSame(DeliveryStatus::Received, $this->delivery($link, 1)->status);
        $this->assertSame($this->odoo->log[1]['body'], $this->odoo->log[2]['body']);
    }

    #[Test]
    public function attempts_are_limited_wait_as_asked_and_end_in_one_question_without_losing_anything(): void
    {
        $links = [$this->link($this->product(card: 1)), $this->link($this->product(card: 2))];
        $this->on();
        $this->odoo->next = [429];
        $this->run_();
        $this->travel(7100)->seconds();
        $this->assertSame(0, $this->run_());
        $this->travel(101)->seconds();

        $this->odoo->next = array_fill(0, 20, 'lost before');
        for ($day = 0; $day < 10; $day++) {
            $this->run_();
            $this->travel(1)->days();
        }
        $this->assertSame([ReceiverStatus::Stopped, 'unreachable'], [$this->receiver->refresh()->status, $this->receiver->stop_reason]);
        $this->assertCount(6, $this->odoo->log);
        $this->assertCount(1, array_unique(array_column($this->odoo->log, 'body')));

        $this->odoo->next = [];
        $this->on();
        $this->assertSame(3, $this->run_());
        foreach ($links as $link) {
            $this->assertSame(DeliveryStatus::Received, $this->delivery($link, 1)->status);
        }
    }

    #[Test]
    public function a_refused_access_stops_this_exchange_only(): void
    {
        $link = $this->link($this->product());
        $this->on();
        $this->odoo->key = 'another key';
        $this->run_();

        $this->assertSame([ReceiverStatus::Stopped, 'access_denied'], [$this->receiver->refresh()->status, $this->receiver->stop_reason]);
        $this->assertCount(1, $this->odoo->log);
        $this->assertTrue($this->receiver->dataSource->refresh()->settings['write_enabled']);
        $this->assertSame(DeliveryStatus::Waiting, $this->delivery($link, 1)->status);
    }

    #[Test]
    public function a_refused_request_holds_its_product_and_no_other(): void
    {
        [$bad, $good] = [$this->link($one = $this->product(card: 1)), $this->link($this->product(card: 2))];
        $this->on();
        $conflict = static fn (string $answer): string => json_encode([...array_diff_key(json_decode($answer, true), ['status' => 1]), 'status' => 'conflict', 'reason' => 'version_conflict']);
        $this->odoo->next = [static fn (string $answer): string => $answer, $conflict];
        $this->run_();
        $this->choose($one, 'Б');
        $this->assertSame(0, $this->run_());
        $statuses = [$this->delivery($bad, 1)->reason, $this->delivery($bad, 2)->status, $this->delivery($good, 1)->status];
        $this->assertSame(['version_conflict', DeliveryStatus::Waiting, DeliveryStatus::Received], $statuses);

        $this->assertSame(1, $this->receivers()->repeat($this->actor, $this->receiver));
        $this->run_();
        $this->assertSame([DeliveryStatus::Received, DeliveryStatus::Received], [$this->delivery($bad, 1)->status, $this->delivery($bad, 2)->status]);
    }

    #[Test]
    public function a_pair_comes_from_the_source_and_another_pair_is_another_link(): void
    {
        $first = $this->product(card: 1);
        $stranger = new Product(['workspace_id' => $this->workspace->id, 'sku' => 'X', 'name' => 'Дриль', 'category_id' => $this->categories['А']->id, 'is_active' => true]);
        $stranger->save();
        $links = app(ClassificationLinks::class);
        $this->assertSame(['opened' => 0, 'skipped' => 1], $links->open($this->actor, $this->receiver, [$stranger->id]));

        $ids = [$this->link($first)->id];
        $this->assertSame(['opened' => 0, 'skipped' => 1], $links->open($this->actor, $this->receiver, [$first->id]));
        $record = SourceRecord::query()->where('product_id', $first->id)->sole();
        foreach ([$stranger, $first] as $product) {
            $record->update(['product_id' => $product->id]);
            $this->assertSame(0, ClassificationLink::query()->where('is_open', true)->count());
            $ids[] = $this->link($product)->id;
        }
        $this->assertCount(3, array_unique($ids));

        // Two people at the same moment: the database has the last word.
        $this->assertThrows(fn () => ClassificationLink::query()->create(['workspace_id' => $this->workspace->id, 'receiver_id' => $this->receiver->id,
            'product_id' => $stranger->id, 'source_record_id' => $record->id, 'template_id' => 1]), UniqueConstraintViolationException::class);
    }

    #[Test]
    public function a_pair_changed_past_the_model_is_noticed_before_sending(): void
    {
        $link = $this->link($this->product());
        $this->on();
        DB::table('source_records')->where('id', $link->source_record_id)->update(['external_id' => '77']);
        $this->run_();
        $this->assertSame(['tree 2'], $this->seen());
        $this->assertSame([null, 'pair_changed'], [$link->refresh()->is_open, $link->close_reason]);
    }

    #[Test]
    public function data_that_does_not_fit_the_contract_is_neither_cut_nor_sent(): void
    {
        $link = $this->link($product = $this->product());
        $this->on();
        $this->run_();
        $product->refresh()->update(['category_id' => null]);
        $this->categories['А']->refresh()->forceFill(['name' => '   '])->save();
        $this->run_();

        $this->assertSame([DeliveryStatus::Failed, 'category_lost'], [$this->delivery($link, 2)->status, $this->delivery($link, 2)->reason]);
        $this->assertSame([DeliveryStatus::Failed, 'tree_name'], [$this->delivery('tree', 3)->status, $this->delivery('tree', 3)->reason]);
        $this->assertSame([2, 1], [$this->odoo->tree['tree_version'], $this->odoo->facts[$link->id]['assignment_version']]);
    }

    #[Test]
    public function the_limits_of_a_tree_are_exact(): void
    {
        $message = app(ClassificationMessage::class);
        $add = function (int $count, string $name): void {
            $now = now();
            foreach (array_chunk(range(1, $count), 500) as $part) {
                $ids = array_map(static fn (): string => (string) Str::uuid(), $part);
                DB::table('categories')->insert(array_map(fn (string $id): array => ['workspace_id' => $this->workspace->id, 'public_id' => $id, 'name' => $name], $ids));
                $rows = DB::table('categories')->whereIn('public_id', $ids)->pluck('public_id', 'id');
                DB::table('category_node_versions')->insert($rows->map(fn (string $id, int $key): array => ['workspace_id' => $this->workspace->id, 'category_id' => $key,
                    'tree_version' => 2, 'public_id' => $id, 'name' => $name, 'is_active' => true, 'created_at' => $now])->values()->all());
            }
        };
        $tree = $this->delivery('tree', 2);
        $add(9998, 'Вузол');
        $this->assertSame(10_000, json_decode($message->write($tree), true)['count']);
        $add(1, 'Вузол');
        try {
            $message->write($tree);
            $this->fail('10 001 nodes were accepted');
        } catch (Unsendable $refused) {
            $this->assertSame('tree_too_large', $refused->reason);
        }

        // Few nodes, many bytes: 255 letters of two bytes each.
        DB::table('category_node_versions')->where('name', 'Вузол')->where('id', '>', DB::table('category_node_versions')->where('name', 'Вузол')->min('id') + 7500)->delete();
        DB::table('category_node_versions')->where('name', 'Вузол')->update(['name' => str_repeat('я', 255)]);
        $this->assertThrows(static fn () => $message->write($tree), Unsendable::class);
    }

    #[Test]
    public function a_renewed_connection_sends_everything_anew_with_the_same_versions_and_makes_no_conflict(): void
    {
        $link = $this->link($product = $this->product());
        $this->on();
        $this->run_();
        $this->odoo->next = ['lost before'];
        $this->choose($product, 'Б');
        $this->run_();

        $old = $this->odoo->connectionId;
        $connection = $this->receivers()->renew($this->actor, $this->receiver->refresh());
        $this->assertSame(0, $this->run_());
        $this->odoo->connectionId = (string) $connection->id;
        $this->on();
        $before = count($this->odoo->log);
        $this->run_();

        $this->assertSame(['tree 2', 'link 2'], array_slice($this->seen(), $before));
        foreach (array_slice($this->odoo->log, $before) as $row) {
            $this->assertSame('received', json_decode($row['answer'], true)['status']);
        }
        $this->assertSame((string) $link->id, json_decode(array_last($this->odoo->log)['body'], true)['link_id']);
        $this->assertSame('connection_renewed', ClassificationDelivery::query()->where('connection_id', $old)->where('version', 2)->where('stream', $link->id)->sole()->reason);
        $this->assertSame(1, ClassificationConnection::query()->where('is_open', true)->count());
    }

    #[Test]
    public function only_equal_pairs_and_versions_on_all_three_sides_end_a_comparison(): void
    {
        foreach (range(1, 20) as $card) {
            $links[] = $this->link($products[] = $this->product(card: $card));
        }
        $this->on();
        $this->run_();
        $reconciler = app(ClassificationReconciler::class);
        $held = fn (): array => array_values(array_map(static fn (array $fact): array => array_intersect_key($fact, array_flip(['link_id', 'template_id', 'assignment_version', 'category_id'])), $this->odoo->facts));
        $kinds = fn (array $theirs, array $agreed): array => array_column($reconciler->compare($this->receiver, $theirs, $this->odoo->tree['tree_version'], $agreed)->differences, 'kind');
        $agreed = $held();
        $this->assertSame([], $kinds($held(), $agreed));
        $this->assertNotNull($this->receiver->connection()->first()->reconciled_at);

        // Still twenty rows, one of them is another pair.
        $swapped = [...array_slice($held(), 1), [...$held()[0], 'link_id' => (string) Str::uuid(), 'template_id' => 999]];
        $this->assertSame(['missing_at_receiver', 'not_ours'], $kinds($swapped, $agreed));
        $this->assertNull($this->receiver->connection()->first()->reconciled_at);

        // Our receipt says received, the restored receiver knows an older version.
        $this->choose($products[0], 'Б');
        $this->run_();
        $this->assertSame(['receiver_is_behind'], $kinds($agreed, $agreed));
        // Both databases were taken back: only the list kept apart knows it.
        $known = $held();
        $known[0]['assignment_version'] = 9;
        $this->assertSame(['we_are_behind'], $kinds($held(), $known));
        $this->assertSame(['repeated', 'repeated'], $kinds([...$held(), $held()[3]], $agreed = $held()));
        $this->assertSame([], $kinds($held(), $agreed));
    }

    #[Test]
    public function the_comparison_by_files_sends_nothing(): void
    {
        $this->link($this->product());
        $this->on();
        $this->run_();
        $fact = array_values($this->odoo->facts)[0];
        $file = tempnam(sys_get_temp_dir(), 'held');
        file_put_contents($file, "link_id,template_id,assignment_version,category_id\n{$fact['link_id']},1001,1,{$fact['category_id']}\n");
        $this->artisan('classification:reconcile', ['receiver' => $this->receiver->id, '--held' => $file, '--held-tree' => 2, '--agreed' => $file])->expectsOutputToContain('Equal: 1 pairs')->assertSuccessful();
        $this->artisan('classification:reconcile', ['receiver' => $this->receiver->id, '--held' => $file, '--held-tree' => 1, '--agreed' => $file])->assertFailed();
        $this->artisan('classification:reconcile', ['receiver' => $this->receiver->id, '--held' => '/nowhere', '--agreed' => $file])->assertFailed();
        $this->assertCount(2, $this->odoo->log);
        unlink($file);
    }

    #[Test]
    public function another_company_sees_and_changes_nothing(): void
    {
        $this->link($this->product());
        $other = $this->otherWorkspace();
        $stranger = $this->createStaffUser(UserRole::Admin);
        $this->grantExactWorkspacePermissions($other, $stranger, [WorkspacePermissions::MANAGE_CONNECTOR_ACCOUNTS]);
        foreach (['switchOn', 'switchOff', 'renew', 'repeat'] as $action) {
            $this->assertThrows(fn () => $this->receivers()->{$action}($stranger, $this->receiver));
        }
        $foreign = new Product(['workspace_id' => $other->id, 'sku' => 'F', 'name' => 'Чужий', 'is_active' => true]);
        $foreign->save();
        $this->assertSame(['opened' => 0, 'skipped' => 1], app(ClassificationLinks::class)->open($this->actor, $this->receiver, [$foreign->id]));
    }
}
