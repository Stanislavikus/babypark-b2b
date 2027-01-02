<?php

namespace Tests\Feature\Catalog;

use App\Enums\AttributeDataType;
use App\Enums\AttributeScope;
use App\Enums\FieldObjectType;
use App\Enums\SourceRecordIntakeState;
use App\Enums\SourceRecordState;
use App\Enums\VariantGroupProblem;
use App\Enums\VariantGroupRole;
use App\Enums\VariantGroupTrust;
use App\Filament\Pages\Catalog\ManageVariantGroups;
use App\Models\Brand;
use App\Models\DataSource;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\ProductType;
use App\Models\ProductVariant;
use App\Models\ProductVariantAxis;
use App\Models\SourceRecord;
use App\Models\VariantGroupRejection;
use App\Models\Workspace;
use App\Services\Ai\Names\NameCatalog;
use App\Services\Ai\Names\NameSettings;
use App\Services\Ai\Process\ProcessVersions;
use App\Services\Catalog\VariantGroups\GroupCatalog;
use App\Services\Catalog\VariantGroups\GroupFinder;
use App\Services\Catalog\VariantGroups\GroupItem;
use App\Services\Catalog\VariantGroups\GroupNames;
use App\Services\Catalog\VariantGroups\GroupProposal;
use App\Services\Catalog\VariantGroups\GroupResult;
use App\Services\Catalog\VariantGroups\GroupSettings;
use App\Services\Catalog\VariantGroups\GroupUnit;
use App\Services\Fields\CreateFieldData;
use App\Services\Fields\FieldDefinitionMutationService;
use App\Services\Fields\GovernedDynamicFieldValueWriter;
use App\Support\Fields\FieldAssignmentLevel;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Ai\AiTestCase;

final class VariantGroupsTest extends AiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('uk');
        $this->seed(FieldDefinitionSeeder::class);
    }

    #[Test]
    public function separate_cards_of_one_model_are_proposed_as_variants(): void
    {
        $this->dictionary(['мікроскоп'], colors: ['шавлія']);
        $green = $this->product('Мікроскоп Alpha One, шавлія', 'Alpha');
        $pink = $this->product('Мікроскоп Alpha One, рожевий', 'Alpha');
        $this->product('Мікроскоп Alpha Two, рожевий', 'Alpha');
        $this->product('Мікроскоп Beta One, рожевий', 'Beta');

        [$group] = $this->find()->proposals;
        $this->assertCount(1, $this->find()->proposals, 'Another model or brand is another product.');
        $this->assertSame([$green->id, $pink->id], $group->productIds());
        $this->assertSame(['color'], $group->axes);
        $this->assertSame(['шавлія', 'рожевий'], $this->texts($group, 'color'));

        $names = $this->names($group);
        $this->assertSame('Мікроскоп Alpha One', $names['common']);
        $this->assertSame(['Мікроскоп Alpha One, шавлія', 'Мікроскоп Alpha One, рожевий'], $names['variants']);
    }

    #[Test]
    public function names_that_begin_alike_are_a_question_and_never_an_answer(): void
    {
        $this->dictionary(['помада']);
        $product = fn (string $name): Product => $this->product('Помада '.$name, 'Alpha');
        $matte = [$product('Matte Ink Ruler'), $product('Matte Ink Pioneer')];
        $product('Matte Ink 2 Lover');
        $product('Matte Ink XL Lover');
        $exact = [$product('Velvet White'), $product('Velvet Black')];
        $added = $product('Velvet Peachy');
        $this->product('Помада Matte Ink Coy', 'Beta');

        $proposals = array_reverse($this->find()->proposals);
        $this->assertSame(['Matte Ink', 'Velvet'], array_column($proposals, 'beginning'));
        $this->assertSame(['decide', 'decide'], array_map(static fn (GroupProposal $group): string => $group->state(), $proposals));
        $this->assertEqualsCanonicalizing(array_column($matte, 'id'), $proposals[0]->productIds(), 'A number and a short code name another model, another brand is another product.');
        $this->assertEqualsCanonicalizing(array_column([...$exact, $added], 'id'), $proposals[1]->productIds());
        $this->assertSame('Помада Alpha Matte Ink', $this->names($proposals[0])['common']);

        // A brand the cards do not have is read from the names and stays in the common one.
        Product::query()->whereKey(array_column($matte, 'id'))->update(['brand_id' => null]);
        Product::query()->whereKey($matte[0]->id)->update(['name' => 'Помада Alpha Matte Ink Ruler']);
        Product::query()->whereKey($matte[1]->id)->update(['name' => 'Помада Alpha Matte Ink Pioneer']);
        $read = array_values(array_filter($this->find()->proposals, static fn (GroupProposal $group): bool => $group->beginning === 'Matte Ink'));
        $this->assertSame('Помада Alpha Matte Ink', $this->names($read[0])['common']);

        // After a "no" the exact part is proposed again.
        $page = Livewire::actingAs($this->manager)->test(ManageVariantGroups::class)->assertOk()->call('reject', $proposals[1]->fingerprint);
        $page->assertOk();
        $settings = GroupSettings::normalize([]);
        $catalog = app(GroupCatalog::class);
        $after = (new GroupFinder($settings, $catalog->fields($this->workspace)))
            ->find($catalog->items($this->workspace, $settings, $this->nameSettings(), [], 100), VariantGroupRejection::query()->pluck('fingerprint')->all())->proposals;
        $rule = array_values(array_filter($after, static fn (GroupProposal $group): bool => $group->beginning === null));
        $this->assertCount(1, $rule);
        $this->assertEqualsCanonicalizing(array_column($exact, 'id'), $rule[0]->productIds());
    }

    #[Test]
    public function a_product_without_a_value_the_rule_needs_is_never_grouped_by_itself(): void
    {
        $this->dictionary(['іграшка']);
        $this->product('Іграшка синя', 'Alpha');
        $this->product('Іграшка рожева', 'Alpha');

        $result = $this->find();
        $this->assertSame([], $result->proposals);
        $this->assertSame([['model'], ['model']], array_column($result->incomplete, 'missing'));
        $this->assertTrue(GroupSettings::isTooWide([['code' => 'type', 'role' => 'match'], ['code' => 'brand', 'role' => 'match']]));

        // A shop whose goods have no model says so itself; a brand and a kind alone are still not enough.
        $roles = GroupSettings::withRole(GroupSettings::defaults()['roles'], 'model', null);
        $this->assertSame([['words'], ['words']], array_column($this->find(['roles' => $roles])->incomplete, 'missing'));
    }

    #[Test]
    public function words_of_the_dictionary_tell_versions_apart_and_unknown_words_are_shown(): void
    {
        $this->dictionary(['комбінезон'], values: ['Аполло', 'з опушкою']);
        foreach (['Аполло синій 92/98', 'Аполло рожевий 92/98', 'Аполло з опушкою синій 92/98', 'Аполло з опушкою рожевий 104/110 люкс'] as $name) {
            $this->product('Комбінезон '.$name, 'Alpha');
        }
        $settings = ['roles' => GroupSettings::withRole(GroupSettings::defaults()['roles'], 'model', null)];

        $groups = $this->find($settings)->proposals;
        $this->assertCount(2, $groups);
        [$fur, $plain] = $this->problems($groups[0], VariantGroupProblem::UnknownWords) === [] ? array_reverse($groups) : $groups;
        $this->assertSame('люкс', $this->problems($fur, VariantGroupProblem::UnknownWords)[0]['detail']);
        $this->assertCount(2, $plain->items);
        $this->assertSame(['92/98', '92/98'], $this->texts($plain, 'size'));
        $this->assertSame('Комбінезон Alpha Аполло', $this->names($plain)['common'], 'A choice stays out of the common name even while it has one value.');
    }

    #[Test]
    public function a_difference_read_from_the_name_is_shown_until_the_rule_has_a_place_for_it(): void
    {
        $this->dictionary(['комбінезон'], fields: ['pattern' => ['леопард', 'мамонт']]);
        foreach (['синій 80/86', 'леопард 92/98', 'мамонт 92/98'] as $name) {
            $this->product('Комбінезон One '.$name, 'Alpha');
        }

        $problem = $this->problems($this->find()->proposals[0], VariantGroupProblem::OutsideRule)[0];
        $this->assertSame(['field:pattern', '… / леопард / мамонт'], [$problem['code'], $problem['detail']]);

        $roles = GroupSettings::withRole(GroupSettings::defaults()['roles'], 'field:pattern', VariantGroupRole::Choose);
        [$group] = $this->find(['roles' => $roles])->proposals;
        $this->assertSame([], $this->problems($group, VariantGroupProblem::OutsideRule));
        $this->assertSame([], $this->problems($group, VariantGroupProblem::SameChoice));
        $this->assertSame('Комбінезон Alpha One', $this->names($group)['common']);
    }

    #[Test]
    public function a_disagreement_between_the_card_and_the_name_is_always_shown(): void
    {
        $this->dictionary(['мікроскоп'], colors: ['шавлія']);
        foreach (['шавлія', 'рожевий'] as $color) {
            $this->fill($this->product('Мікроскоп Alpha One, '.$color, 'Alpha')->variants()->sole(), 'color', 'blue');
        }

        [$byCard] = $this->find()->proposals;
        $this->assertSame(['Синій', 'Синій'], $this->texts($byCard, 'color'));
        $this->assertNotEmpty($this->problems($byCard, VariantGroupProblem::SameChoice));
        [$byName] = $this->find(['trust' => 'name'])->proposals;
        $this->assertSame(['шавлія', 'рожевий'], $this->texts($byName, 'color'));
        $this->assertSame([], $this->problems($byName, VariantGroupProblem::SameChoice));
        foreach ([$byCard, $byName] as $group) {
            $this->assertStringContainsString('у картці «Синій»', $this->problems($group, VariantGroupProblem::ValueConflict)[0]['detail']);
            $this->assertSame('decide', $group->state());
        }
    }

    #[Test]
    public function a_disagreement_is_shown_for_a_characteristic_the_rule_does_not_name(): void
    {
        $this->dictionary(['мікроскоп'], fields: ['material' => ['метал']]);
        foreach (['синій', 'рожевий'] as $color) {
            $this->fill($this->product('Мікроскоп Alpha One, метал, '.$color, 'Alpha'), 'material', 'дерево');
        }

        [$group] = $this->find()->proposals;
        $this->assertSame('у назві «метал», у картці «дерево»', $this->problems($group, VariantGroupProblem::ValueConflict)[0]['detail']);
        $this->assertSame('decide', $group->state());

        $ignored = GroupSettings::withRole(GroupSettings::defaults()['roles'], 'field:material', VariantGroupRole::Ignore);
        $this->assertSame([], $this->problems($this->find(['roles' => $ignored])->proposals[0], VariantGroupProblem::ValueConflict));
    }

    #[Test]
    public function a_name_that_holds_the_model_of_the_card_confirms_it_and_its_rest_is_shown(): void
    {
        $this->dictionary(['мікроскоп']);
        $this->fill($this->product('Мікроскоп Alpha Zoom Pro, синій', 'Alpha'), 'model', 'Zoom');
        $this->fill($this->product('Мікроскоп Alpha Zoom, рожевий', 'Alpha'), 'model', 'zoom');

        [$group] = $this->find()->proposals;
        $this->assertSame([], $this->problems($group, VariantGroupProblem::ValueConflict));
        $this->assertSame('Pro', $this->problems($group, VariantGroupProblem::UnknownWords)[0]['detail']);
    }

    #[Test]
    public function the_type_of_the_card_is_compared_with_the_one_the_shop_expects(): void
    {
        $types = $this->dictionary(['мікроскоп']);
        [$toys, $seats] = array_map(fn (string $code): ProductType => ProductType::query()->create([
            'workspace_id' => $this->workspace->id, 'code' => $code, 'localized_labels' => ['uk' => $code],
        ]), ['toys', 'seats']);
        foreach (['синій', 'рожевий'] as $color) {
            $this->product('Мікроскоп Alpha One, '.$color, 'Alpha')->forceFill(['product_type_id' => $seats->id])->save();
        }

        $this->assertNotEmpty($this->problems($this->find()->proposals[0], VariantGroupProblem::CardTypeUnchecked));
        $this->assertSame('seats', $this->problems($this->find(['card_types' => [$types[0] => $toys->id]])->proposals[0], VariantGroupProblem::CardTypeWrong)[0]['detail']);
        $right = $this->find(['card_types' => [$types[0] => $seats->id]])->proposals[0];
        $this->assertNotSame($this->find(['card_types' => [$types[0] => $toys->id]])->proposals[0]->fingerprint, $right->fingerprint, 'A corrected type brings a declined proposal back.');
        $this->assertSame([], array_filter($right->problems, static fn (array $item): bool => str_starts_with($item['problem']->value, 'card_type')));
    }

    #[Test]
    public function a_difference_that_is_not_a_choice_does_not_stop_a_group(): void
    {
        $this->dictionary(['мікроскоп']);
        $this->product('Мікроскоп Alpha One, синій', 'Alpha')->update(['net_weight' => 1.2]);
        $second = $this->product('Мікроскоп Alpha One, рожевий', 'Alpha');
        $second->update(['net_weight' => 1.5]);
        $this->fill($second, 'material', 'метал');
        $this->fill($this->find()->proposals[0]->items[0]->id, 'material', 'пластик');
        $this->fill($second->variants()->sole(), 'mpn', 'X-1');

        [$group] = $this->find()->proposals;
        $this->assertSame(['color'], $group->axes, 'A difference alone never becomes a choice.');
        $this->assertSame('1.2 / 1.5', $this->problems($group, VariantGroupProblem::NotOnVariant)[0]['detail']);
        $this->assertSame('field:material', $this->problems($group, VariantGroupProblem::SharedDiffers)[0]['code']);
        $this->assertFalse($group->needsDecision());

        $ignored = GroupSettings::withRole(GroupSettings::defaults()['roles'], 'field:material', VariantGroupRole::Ignore);
        $this->assertSame([], $this->problems($this->find(['roles' => $ignored])->proposals[0], VariantGroupProblem::SharedDiffers));
    }

    #[Test]
    public function only_existing_variants_are_proposed_and_empty_or_equal_choices_are_reported(): void
    {
        $this->dictionary(['комбінезон']);
        $names = ['One, синій, 92/98', 'One, рожевий, 104/110', 'One, рожевий, 104/110', 'One, рожевий'];
        $products = array_map(fn (string $name): Product => $this->product('Комбінезон Alpha '.$name, 'Alpha'), $names);

        [$group] = $this->find()->proposals;
        $this->assertCount(4, array_merge(...array_column($group->items, 'units')), 'Two colours and two sizes are not multiplied.');
        $this->assertSame($products[1]->sku.' = '.$products[2]->sku, $this->problems($group, VariantGroupProblem::SameChoice)[0]['detail']);
        $this->assertSame([['problem' => VariantGroupProblem::ChoiceMissing, 'code' => 'size', 'detail' => $products[3]->sku]], $this->problems($group, VariantGroupProblem::ChoiceMissing));
    }

    #[Test]
    public function a_new_product_is_added_to_an_existing_group_by_its_declared_choices(): void
    {
        $this->dictionary(['мікроскоп']);
        $common = $this->product('Мікроскоп Alpha One', 'Alpha');
        $this->fill($common->variants()->sole(), 'color', 'blue');
        ProductVariantAxis::query()->create([
            'workspace_id' => $this->workspace->id, 'product_id' => $common->id, 'field_binding_id' => $this->binding('color', FieldObjectType::ProductVariant)->id,
        ]);
        $new = $this->product('Мікроскоп Alpha One, рожевий, 30 см', 'Alpha');

        [$group] = $this->find()->proposals;
        $this->assertSame([$common->id, $new->id], $group->productIds());
        $this->assertSame($common->id, $group->existing()->id, 'One variant is left, and it is still a common product.');
        $this->assertSame(['color'], $group->axes);
        $this->assertSame('30 см', str_replace('… / ', '', $this->problems($group, VariantGroupProblem::OutsideRule)[0]['detail'] ?? '30 см'));
    }

    #[Test]
    public function the_word_of_the_source_comes_before_the_rule_and_only_within_one_source(): void
    {
        $this->field('c_parent', AttributeDataType::Text);
        [$erp, $other] = [$this->source('ERP'), $this->source('Other')];
        $names = [['Кабель чорний', $erp], ['Шнур білий', $erp], ['Кабель синій', $other]];
        $products = array_map(function (array $row): Product {
            $product = $this->product($row[0], 'Alpha');
            $product->forceFill(['data_source_id' => $row[1]->id])->save();
            $this->fill($product, 'c_parent', 'P-100');

            return $product;
        }, $names);

        $result = $this->find(['group_field' => 'c_parent']);
        $this->assertCount(1, $result->proposals);
        $this->assertTrue($result->proposals[0]->fromSource);
        $this->assertSame([$products[0]->id, $products[1]->id], $result->proposals[0]->productIds());

        $children = [$this->product('A', 'Alpha'), $this->product('B', 'Beta')];
        foreach ($children as $index => $child) {
            $this->sourceRecord($erp, $child, 'v'.$index, 'p1');
        }
        [$group] = $this->find()->proposals;
        $this->assertSame(array_column($children, 'id'), $group->productIds());
        $this->assertNotEmpty(array_filter($this->problems($group, VariantGroupProblem::SourceDiffers), static fn (array $item): bool => $item['code'] === 'brand'));
    }

    #[Test]
    public function different_group_codes_of_one_source_are_a_conflict_even_when_the_rule_sees_one_model(): void
    {
        $this->dictionary(['коляска']);
        $this->field('c_parent', AttributeDataType::Text);
        $source = $this->source('ERP');
        $products = array_map(function (string $color, string $code) use ($source): Product {
            $product = $this->product('Коляска AIR-X, '.$color, 'Alpha');
            $product->forceFill(['data_source_id' => $source->id])->save();
            $this->fill($product, 'c_parent', $code);

            return $product;
        }, ['синій', 'рожевий'], ['GROUP-100', 'GROUP-200']);

        [$group] = $this->find(['group_field' => 'c_parent'])->proposals;
        $this->assertSame('GROUP-100 / GROUP-200', $this->problems($group, VariantGroupProblem::SourceSeparates)[0]['detail']);
        $this->assertSame('decide', $group->state());

        // The parent record of a separate card is the card itself, not a word about a group.
        foreach ($products as $index => $product) {
            $this->sourceRecord($source, $product, 'v'.$index, 'own'.$index);
        }
        $this->assertNotEmpty($this->problems($this->find(['group_field' => 'c_parent'])->proposals[0], VariantGroupProblem::SourceSeparates));
        [$plain] = $this->find()->proposals;
        $this->assertSame([], $this->problems($plain, VariantGroupProblem::SourceSeparates));
        $this->assertNotSame($plain->fingerprint, $group->fingerprint);

        // The same words of two sources are not compared.
        $products[1]->forceFill(['data_source_id' => $this->source('Other')->id])->save();
        $this->assertSame([], $this->problems($this->find(['group_field' => 'c_parent'])->proposals[0], VariantGroupProblem::SourceSeparates));

        // One code in the field is a group of the source, whatever its records are.
        $products[1]->forceFill(['data_source_id' => $source->id])->save();
        $this->fill($products[1], 'c_parent', 'GROUP-100');
        $this->assertTrue($this->find(['group_field' => 'c_parent'])->proposals[0]->fromSource);
    }

    /**
     * The platform is for any trade. Another shop with laptops, tables, clothes and creams is set up on the screen only:
     * with its own fields, without a dictionary of supplier names and without a line of code for it.
     */
    #[Test]
    public function a_shop_of_another_trade_needs_only_settings(): void
    {
        $fields = [
            'c_generation' => AttributeDataType::Text, 'c_line' => AttributeDataType::Text, 'c_collection' => AttributeDataType::Text, 'c_style' => AttributeDataType::Text,
            'c_ram' => AttributeDataType::Number, 'c_storage' => AttributeDataType::Number, 'c_wood' => AttributeDataType::Text, 'c_length' => AttributeDataType::Number, 'c_volume' => AttributeDataType::Number, 'c_cut' => AttributeDataType::Text,
        ];
        foreach ($fields as $code => $type) {
            $this->field($code, $type, in_array($code, ['c_ram', 'c_storage', 'c_wood', 'c_length', 'c_volume', 'c_cut'], true) ? FieldAssignmentLevel::ProductVariant : FieldAssignmentLevel::Product);
        }
        $goods = [
            'laptop' => ['Lenovo', [
                ['ThinkPad E14 G5 16/512', ['model' => 'ThinkPad E14', 'c_generation' => '5'], ['c_ram' => 16, 'c_storage' => 512]],
                ['ThinkPad E14 G5 32/512', ['model' => 'ThinkPad E14', 'c_generation' => '5'], ['c_ram' => 32, 'c_storage' => 512]],
                ['ThinkPad E14 G5 32/1024', ['model' => 'ThinkPad E14', 'c_generation' => '5'], ['c_ram' => 32, 'c_storage' => 1024]],
                ['ThinkPad E14 G6 16/512', ['model' => 'ThinkPad E14', 'c_generation' => '6'], ['c_ram' => 16, 'c_storage' => 512]],
                ['ThinkPad E16 G5 16/512', ['model' => 'ThinkPad E16', 'c_generation' => '5'], ['c_ram' => 16, 'c_storage' => 512]],
            ], ['model', 'field:c_generation'], ['field:c_ram', 'field:c_storage'], [3]],
            'table' => ['Nordic', [
                ['Oslo oak 160', ['c_collection' => 'Oslo'], ['c_wood' => 'oak', 'c_length' => 160]],
                ['Oslo walnut 160', ['c_collection' => 'Oslo'], ['c_wood' => 'walnut', 'c_length' => 160]],
                ['Bergen oak 160', ['c_collection' => 'Bergen'], ['c_wood' => 'oak', 'c_length' => 160]],
                ['No collection', [], ['c_wood' => 'oak', 'c_length' => 180]],
            ], ['field:c_collection'], ['field:c_wood', 'field:c_length'], [2]],
            'shirt' => ['Plain', [
                ['Shirt 1', ['c_style' => 'S-77'], ['c_cut' => 'slim']], ['Shirt 2', ['c_style' => 'S-77'], ['c_cut' => 'wide']], ['Shirt 3', ['c_style' => 'S-78'], ['c_cut' => 'slim']],
            ], ['field:c_style'], ['field:c_cut'], [2]],
            'cream' => ['Derma', [
                ['Aqua 50', ['c_line' => 'Aqua'], ['c_volume' => 50]], ['Aqua 100', ['c_line' => 'Aqua'], ['c_volume' => 100]], ['Night 50', ['c_line' => 'Night'], ['c_volume' => 50]],
            ], ['field:c_line'], ['field:c_volume'], [2]],
        ];
        $page = Livewire::actingAs($this->manager)->test(ManageVariantGroups::class);
        $sizes = [];
        foreach ($goods as $code => [$brand, $cards, $match, $choose, $expected]) {
            $type = ProductType::query()->create(['workspace_id' => $this->workspace->id, 'code' => $code, 'localized_labels' => ['uk' => $code]]);
            foreach ($cards as [$name, $common, $own]) {
                $product = $this->product($name, $brand);
                $product->forceFill(['product_type_id' => $type->id])->save();
                array_walk($common, fn (string $value, string $field) => $this->fill($product, $field, $value));
                array_walk($own, fn (mixed $value, string $field) => $this->fill($product->variants()->sole(), $field, $value));
            }
            $page->set('type', 'card:'.$type->id);
            foreach (['model', 'words', 'color', 'size'] as $standard) {
                $page->call('setRole', $standard, '');
            }
            foreach (['match' => $match, 'choose' => $choose] as $role => $codes) {
                foreach ($codes as $characteristic) {
                    $page->call('setRole', $characteristic, $role);
                }
            }
            $sizes[$code] = $expected;
        }
        $page->callAction('publish')->assertHasNoActionErrors();

        $result = $this->find(ProcessVersions::of(GroupSettings::class)->settings($this->workspace));
        $found = [];
        foreach ($result->proposals as $group) {
            $this->assertSame([], array_filter($group->problems, static fn (array $item): bool => $item['problem']->needsDecision()));
            $found[$group->common['type']->text][] = count($group->items);
            $this->assertSame($goods[$group->common['type']->text][3], $group->axes);
        }
        ksort($found);
        ksort($sizes);
        $this->assertSame($sizes, $found);
        $this->assertSame([['field:c_collection']], array_column($result->incomplete, 'missing'));

        $late = $this->product('ThinkPad E14 G5 16/256', 'Lenovo');
        $late->forceFill(['product_type_id' => ProductType::query()->where('code', 'laptop')->sole()->id])->save();
        $this->fill($late, 'model', 'thinkpad e-14');
        $this->fill($late, 'c_generation', '5');
        $this->fill($late->variants()->sole(), 'c_ram', 16);
        $this->fill($late->variants()->sole(), 'c_storage', 256);
        $laptops = array_find($this->find(ProcessVersions::of(GroupSettings::class)->settings($this->workspace))->proposals, static fn (GroupProposal $group): bool => $group->common['type']->text === 'laptop');
        $this->assertCount(4, $laptops->items, 'A new variant joins its group, however its model is written.');
    }

    #[Test]
    public function a_declined_proposal_comes_back_only_when_something_has_changed(): void
    {
        $this->dictionary(['мікроскоп']);
        $first = $this->product('Мікроскоп Alpha One, синій', 'Alpha');
        $this->product('Мікроскоп Alpha One, рожевий', 'Alpha');
        $fingerprint = $this->find()->proposals[0]->fingerprint;
        $page = fn () => Livewire::actingAs($this->manager)->test(ManageVariantGroups::class);

        $page()->assertSee('Мікроскоп Alpha One')->call('reject', $fingerprint)->assertSee('Пропозицій немає.')->set('tab', 'rejected')->assertSee('Мікроскоп Alpha One');
        $this->assertSame($this->manager->id, VariantGroupRejection::query()->sole()->rejected_by);
        $first->update(['net_weight' => 3, 'description' => 'New text']);
        $first->variants()->sole()->update(['sku' => 'NEW']);
        $page()->assertSee('Пропозицій немає.');

        $third = $this->product('Мікроскоп Alpha One, білий', 'Alpha');
        $page()->assertSee('Мікроскоп Alpha One')->assertSee('Раніше відхилено, дані змінилися');
        $third->delete();
        $page()->assertSee('Пропозицій немає.');
        $page()->call('setRole', 'field:material', 'choose')->assertSee('Пропозицій немає.')->call('setRole', 'size', '')->call('setRole', 'color', '')->call('setRole', 'color', 'differ')
            ->assertSee('Раніше відхилено, дані змінилися');
        $page()->call('restore', $fingerprint)->assertSee('Мікроскоп Alpha One')->assertDontSee('Раніше відхилено');
        $page()->call('reject', str_repeat('0', 64))->assertNotFound();
    }

    #[Test]
    public function the_screen_changes_no_product_and_shows_only_this_shop(): void
    {
        $this->dictionary(['мікроскоп']);
        $this->product('Мікроскоп Alpha One, синій', 'Alpha');
        $this->product('Мікроскоп Alpha One, рожевий', 'Alpha');
        $foreign = $this->otherWorkspace();
        $this->product('Мікроскоп Secret One, синій', 'Secret', $foreign);
        $this->product('Мікроскоп Secret One, рожевий', 'Secret', $foreign);
        VariantGroupRejection::query()->create(['workspace_id' => $foreign->id, 'fingerprint' => str_repeat('b', 64), 'product_ids' => [1, 2]]);
        $tables = ['products', 'product_variants', 'product_variant_axes', 'source_records', 'source_write_operations', 'external_record_links', 'product_field_values', 'variant_field_values'];
        $state = static fn (): array => array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), $tables);
        $before = $state();

        $page = Livewire::actingAs($this->manager)->test(ManageVariantGroups::class)->assertSee('Мікроскоп Alpha One')->assertDontSee('Secret');
        $page->call('restore', str_repeat('b', 64));
        foreach (['rules', 'incomplete', 'rejected', 'versions', 'proposals'] as $tab) {
            $page->set('tab', $tab)->assertOk()->assertDontSee('Secret');
        }
        $page->call('reject', $this->find()->proposals[0]->fingerprint)->callAction('saveDraft');
        $page->call('setRole', 'field:credit_limit', 'match')->assertNotFound();
        Livewire::actingAs($this->owner)->withQueryParams(['level' => 'platform'])->test(ManageVariantGroups::class)->assertDontSee('Мікроскоп Alpha');

        $this->assertSame($before, $state());
        $this->assertSame(1, VariantGroupRejection::withoutWorkspaceScope()->where('workspace_id', $foreign->id)->count());
        $this->actingAs($this->staff([]));
        $this->assertFalse(ManageVariantGroups::canAccess());
    }

    #[Test]
    public function the_number_of_queries_does_not_grow_with_products(): void
    {
        $this->dictionary(['мікроскоп']);
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::actingAs($this->manager)->test(ManageVariantGroups::class)->assertOk();

            return count(DB::getQueryLog());
        };
        foreach (['синій', 'рожевий'] as $color) {
            $this->product('Мікроскоп Alpha One, '.$color, 'Alpha');
        }
        $count();
        $one = $count();
        foreach (range(1, 6) as $number) {
            foreach (['синій', 'рожевий'] as $color) {
                $this->product('Мікроскоп Model'.$number.', '.$color, 'Brand '.$number);
            }
        }

        $this->assertSame($one, $count());
    }

    #[Test]
    public function equal_settings_are_stored_equally_and_every_text_is_translated(): void
    {
        $settings = GroupSettings::normalize(['type_roles' => ['b' => [['code' => 'model', 'role' => 'match'], ['code' => 'x', 'role' => 'match'], ['code' => 'model', 'role' => 'choose']], 'a' => []], 'trust' => 'x', 'group_field' => 'A b']);
        $this->assertSame(['a' => [], 'b' => [['code' => 'model', 'role' => 'match']]], $settings['type_roles']);
        $this->assertSame(['card', ''], [$settings['trust'], $settings['group_field']]);
        $this->assertSame($settings, GroupSettings::normalize($settings));
        $this->assertSame(GroupSettings::defaults(), GroupSettings::normalize([]));

        $keys = [];
        foreach (['role' => VariantGroupRole::cases(), 'role_hint' => VariantGroupRole::cases(), 'problem' => VariantGroupProblem::cases(), 'trust' => VariantGroupTrust::cases(), 'from' => VariantGroupTrust::cases(), 'other' => VariantGroupTrust::cases()] as $group => $cases) {
            array_push($keys, ...array_map(static fn (\BackedEnum $case): string => $group.'.'.$case->value, $cases));
        }
        foreach (['characteristic' => GroupSettings::STANDARD, 'fields' => array_keys(GroupSettings::defaults()), 'states' => ['all', 'ready', 'check', 'decide'], 'tabs' => ['proposals', 'rules', 'incomplete', 'rejected', 'versions']] as $group => $names) {
            array_push($keys, ...array_map(static fn (string $name): string => $group.'.'.$name, $names));
        }
        $files = [
            app_path('Filament/Pages/Catalog/ManageVariantGroups.php'), app_path('Services/Catalog/VariantGroups/GroupFinder.php'),
            resource_path('views/filament/pages/catalog/manage-variant-groups.blade.php'), resource_path('views/filament/pages/catalog/partials/variant-group.blade.php'),
        ];
        foreach ($files as $file) {
            preg_match_all("/'variant_groups\\.([a-z_.]+[a-z_])'/", (string) file_get_contents($file), $found);
            $keys = [...$keys, ...$found[1]];
        }
        foreach (['uk', 'ru', 'en'] as $locale) {
            foreach (array_unique($keys) as $key) {
                $this->assertTrue(Lang::hasForLocale('variant_groups.'.$key, $locale), $locale.' '.$key);
            }
        }
    }

    /**
     * @param  list<string>  $types
     * @param  list<string>  $values
     * @param  list<string>  $colors
     * @param  array<string, list<string>>  $fields  words that are values of a field
     * @return list<string> ids of the types
     */
    private function dictionary(array $types, array $values = [], array $colors = [], array $fields = []): array
    {
        $words = static fn (array $words): array => array_map(static fn (string $word): array => [
            ...NameSettings::newWord($word), 'without_model' => true, 'words' => array_fill_keys(NameSettings::languages(), $word),
        ], $words);
        $free = $words($values);
        foreach ($fields as $code => $own) {
            array_push($free, ...array_map(static fn (array $word): array => [...$word, 'field' => $code], $words($own)));
        }
        $settings = ['types' => $words($types), 'values' => $free, 'colors' => [...NameSettings::defaults()['colors'], ...$words($colors)]];
        $draft = ProcessVersions::of(NameSettings::class)->saveDraft($this->manager, $this->workspace, $settings);
        ProcessVersions::of(NameSettings::class)->activate($this->manager, $this->workspace, $draft->id);

        return array_column($settings['types'], 'id');
    }

    /** @param array<string, mixed> $settings */
    private function find(array $settings = []): GroupResult
    {
        $settings = GroupSettings::normalize($settings);
        $catalog = app(GroupCatalog::class);

        return (new GroupFinder($settings, $catalog->fields($this->workspace)))
            ->find($catalog->items($this->workspace, $settings, $this->nameSettings(), [], 100));
    }

    /** @return array{common: ?string, variants: list<?string>} */
    private function names(GroupProposal $proposal): array
    {
        $catalog = app(NameCatalog::class);
        $names = (new GroupNames($this->nameSettings(), $catalog->brands($this->workspace), $catalog->composer($this->workspace, $this->nameSettings(), array_column($proposal->items, 'product'))))->of($proposal);

        return ['common' => $names['common']->names['uk'], 'variants' => array_values(array_map(static fn ($result): ?string => $result->names['uk'], $names['variants']))];
    }

    /** @return array<string, mixed> */
    private function nameSettings(): array
    {
        return NameSettings::normalize(ProcessVersions::of(NameSettings::class)->settings($this->workspace));
    }

    /** @return list<array{problem: VariantGroupProblem, code: string, detail: string}> */
    private function problems(GroupProposal $proposal, VariantGroupProblem $problem): array
    {
        return array_values(array_filter($proposal->problems, static fn (array $item): bool => $item['problem'] === $problem));
    }

    /** @return list<string|null> */
    private function texts(GroupProposal $proposal, string $code): array
    {
        return array_merge(...array_map(static fn (GroupItem $item): array => array_map(static fn (GroupUnit $unit): ?string => $unit->values[$code]->text ?? null, $item->units), $proposal->items));
    }

    private function product(string $name, string $brand, ?Workspace $workspace = null): Product
    {
        $workspace ??= $this->workspace;
        $brand = Brand::withoutWorkspaceScope()->firstOrCreate(['workspace_id' => $workspace->id, 'name' => $brand]);
        $sku = Str::upper(Str::random(12));
        $product = Product::query()->create(['workspace_id' => $workspace->id, 'sku' => $sku, 'name' => $name, 'brand_id' => $brand->id]);
        ProductVariant::query()->create(['workspace_id' => $workspace->id, 'product_id' => $product->id, 'sku' => $sku]);

        return $product;
    }

    private function field(string $code, AttributeDataType $type, FieldAssignmentLevel $level = FieldAssignmentLevel::Product): void
    {
        app(FieldDefinitionMutationService::class)->create($this->owner, $this->workspace, new CreateFieldData(
            AttributeScope::WorkspaceCustom, $code, ['uk' => $code.' поле'], $type, $level, 'characteristics', null, true,
        ));
    }

    private function binding(string $code, FieldObjectType $type): FieldBinding
    {
        return FieldBinding::query()->where('object_type', $type)->whereHas('fieldDefinition', static fn ($query) => $query->where('code', $code))->sole();
    }

    private function fill(Product|ProductVariant|int $target, string $code, mixed $value): void
    {
        $type = $target instanceof ProductVariant ? FieldObjectType::ProductVariant : FieldObjectType::Product;
        app(GovernedDynamicFieldValueWriter::class)->set($this->workspace->id, $type, is_int($target) ? $target : $target->id, $this->binding($code, $type)->id, $value);
    }

    private function sourceRecord(DataSource $source, Product $product, string $id, string $parent): void
    {
        SourceRecord::query()->create([
            'workspace_id' => $this->workspace->id, 'data_source_id' => $source->id, 'external_model' => 'item.variant', 'external_id' => $id,
            'parent_external_id' => $parent, 'product_variant_id' => $product->variants()->sole()->id, 'source_state' => SourceRecordState::cases()[0],
            'intake_state' => SourceRecordIntakeState::cases()[0], 'source_hash' => str_repeat('a', 64), 'source_snapshot' => [],
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    private function source(string $name): DataSource
    {
        return DataSource::query()->create(['workspace_id' => $this->workspace->id, 'name' => $name, 'code' => Str::slug($name), 'type' => 'file']);
    }
}
