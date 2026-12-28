<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\BrandLookupState;
use App\Enums\BrandSourceState;
use App\Filament\Resources\BrandResource;
use App\Filament\Resources\BrandResource\Livewire\BrandReview;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Filament\Resources\BrandResource\RelationManagers\SourcesRelationManager;
use App\Filament\Resources\BrandResource\Support\BrandLookupUi;
use App\Jobs\Ai\LookUpBrandJob;
use App\Models\Brand;
use App\Models\BrandLookup;
use App\Models\BrandSource;
use App\Models\Category;
use App\Models\FieldBinding;
use App\Models\Product;
use App\Models\User;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiResult;
use App\Services\Ai\DataCall;
use App\Services\Catalog\BrandManager;
use App\Services\Catalog\Brands\BrandFieldPath;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Services\Catalog\Brands\BrandProposals;
use App\Services\Catalog\Brands\BrandSourceRegistry;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Sync\Preview\ProductExecutionAggregateBuilder;
use App\Support\Workspace\WorkspacePermissions;
use Database\Seeders\FieldDefinitionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;

/** Tools and furniture on purpose: nothing here may depend on the trade of the first client. */
final class BrandLookupTest extends AiTestCase
{
    private User $actor;

    private Brand $brand;

    /** @var list<array<string, mixed>|AiFailure> one for each model */
    private array $answers = [];

    /** @var array<string, array{0: int, 1: string}|string> address => status and body, or where it redirects */
    private array $web = [];

    private int $paid = 0;

    /** @var array<string, array{0: string, 1: string, 2?: list<int>}|AiFailure> address => does it fit, what it offers, categories */
    private array $checks = [];

    private int $checked = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->brand = $this->brandNamed('Nordo Tools');
        $this->product($this->brand, $this->category('Дрилі'));
        $this->aiModel('openai');
        $this->aiModel('gemini');

        $this->app->instance(AiGateway::class, new class(function (AiCall $call): AiResult {
            $data = json_decode($call->prompt, true);
            if (isset($data['site'])) {
                $this->checked++;
                [$fits, $note, $ids] = [...($this->checks[$data['site']['address']] ?? ['yes', 'Є такі товари']), []];

                return new AiResult(['fits' => $fits, 'note' => $note, 'category_ids' => $ids], 10, 10, '0.0001', 'ledger');
            }
            $answer = $this->answers[$this->paid++];

            return $answer instanceof AiFailure ? throw new AiCallFailed($answer) : new AiResult($answer, 10, 10, '0.0001', 'ledger');
        }) implements AiGateway
        {

            public function __construct(private readonly \Closure $answer) {}

            public function run(AiCall $call): AiResult
            {
                return ($this->answer)($call);
            }

            public function data(DataCall $call): array
            {
                throw new \LogicException('Not used here.');
            }
        });
        $this->app->instance(ConnectorHttpTransport::class, new class(function (string $url): ConnectorHttpResult {
            $page = $this->web[rtrim($url, '/')] ?? [404, ''];

            return is_string($page) ? new ConnectorHttpResult(301, ['Location' => [$page]], '') : new ConnectorHttpResult($page[0], [], $page[1]);
        }) implements ConnectorHttpTransport
        {

            public function __construct(private readonly \Closure $answer) {}

            public function send(ConnectorOutboundRequest $request): ConnectorHttpResult
            {
                return ($this->answer)((string) $request->request->getUri());
            }
        });

        $this->web['https://nordotools.com'] = [200, <<<'HTML'
            <html lang="en"><head><title>Nordo Tools | Drills</title></head><body>
            <a href="/en"><svg viewBox="0 0 200 60"><circle cx="30" cy="30" r="20" fill="#c00"/></svg></a>
            <img src="/img/visa.png" alt="Visa"><img src="/img/award-logo.png" alt="Best award logo">
            <img src="/img/nordo-tools-logo.png" alt="">
            <a hreflang="de" href="https://www.nordotools.de/start">DE</a>
            <a href="https://nordotoolsparts.com">Parts</a><a href="https://facebook.com/nordotools">f</a>
            </body></html>
            HTML];
        $this->web['https://nordotools.com/img/nordo-tools-logo.png'] = [200, self::png(200, 50)];
        $this->web['https://nordotools.com/img/visa.png'] = [200, self::png(300, 60)];
        $this->web['https://nordotools.com/img/award-logo.png'] = [200, self::png(300, 70)];
    }

    #[Test]
    public function equal_answers_and_an_open_site_are_accepted_with_one_button(): void
    {
        $this->lookUp(self::answer('https://nordotools.com/', 'SE'), self::answer('www.nordotools.com/en', 'se'));

        $lookup = $this->found();
        $this->assertSame(BrandLookupState::Certain, $lookup->state);
        $this->assertNull($this->brand->refresh()->website_url, 'A proposal changes nothing.');
        $this->assertFalse($this->confirms('https://nordotools.com/drill'));
        // The payment sign and the award are no logos of the brand.
        $this->assertSame(['PNG', 'SVG'], collect($lookup->logos)->pluck('format')->sort()->values()->all());
        $this->assertSame(['nordotools.com', 'nordotools.de', 'nordotoolsparts.com'], BrandSource::query()->orderBy('host')->pluck('host')->all());

        $this->assertCount(1, app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace));
        $this->brand->refresh();
        $this->assertSame(['SE', 'https://nordotools.com'], [$this->brand->country_code, $this->brand->website_url]);
        $this->assertTrue($this->confirms('https://shop.nordotools.com/drill'));
        $this->assertFalse($this->confirms('https://nordotools.de/bohrer'), 'Trust does not spread to other domains by itself.');
        $this->assertSame(['nordotools.com'], $this->sites());
        $this->assertSame(BrandLookupState::ChooseLogo, $this->found()->state, 'Regional sites do not hold a brand in the queue.');
    }

    #[Test]
    public function a_site_confirmed_in_the_table_is_still_offered_as_the_site_of_the_brand(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $source = BrandSource::query()->where('host', 'nordotools.com')->sole();
        app(BrandSourceRegistry::class)->change($this->actor, $this->workspace, $source, null, false, false);

        app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace);
        $this->assertSame('https://nordotools.com', $this->brand->refresh()->website_url);
        $this->assertFalse($source->refresh()->takes_facts, 'The choice of a person stays.');
        $this->assertSame(BrandLookupState::ChooseLogo, $this->found()->state);
    }

    #[Test]
    public function different_answers_wait_for_a_person(): void
    {
        $this->web['https://nordo.example.com'] = [200, '<title>Nordo music band</title>'];
        $this->lookUp(self::answer('nordo.example.com', 'US'), self::answer('nordotools.com', 'SE'));

        $lookup = $this->found();
        $this->assertSame(BrandLookupState::Doubtful, $lookup->state);
        $this->assertSame('https://nordotools.com', $lookup->website_url, 'The site that names the brand goes first.');
        $this->assertSame([], app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace));
    }

    #[Test]
    public function two_addresses_of_one_site_are_one_answer_and_a_section_is_kept(): void
    {
        $this->web['https://old-nordo.com'] = 'https://nordotools.com/';
        $this->lookUp(self::answer('old-nordo.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $this->assertTrue($this->found()->is_certain);

        $regional = $this->brandNamed('Fjeld');
        $this->web['https://fjeld.com'] = 'https://www.fjeld.at/?shop=1';
        $this->web['https://www.fjeld.at/?shop=1'] = [200, '<title>Fjeld</title>'];
        $this->lookUp(self::answer('fjeld.com', 'NO'), self::answer('fjeld.com', 'NO'), $regional);
        $this->assertSame('https://fjeld.com', $this->found($regional)->website_url, 'The country of the server decides nothing.');
        $this->assertSame(['fjeld.at', 'fjeld.com'], BrandSource::query()->where('brand_id', $regional->id)->orderBy('host')->pluck('host')->all());

        $section = $this->brandNamed('Holm Garden');
        $this->web['https://holm-group.com/garden'] = [200, '<title>Holm Garden</title>'];
        $this->lookUp(self::answer('holm-group.com/garden', 'DK'), self::answer('holm-group.com/garden/', 'DK'), $section);
        app(BrandLookupService::class)->accept($this->actor, $this->workspace, $section);
        $this->assertTrue($this->confirms('https://www.holm-group.com/garden/saw?x=1', $section));
        $this->assertFalse($this->confirms('https://www.holm-group.com/gardening', $section));
        $this->assertFalse($this->confirms('https://www.holm-group.com/kitchen', $section));
    }

    #[Test]
    public function different_sections_of_one_site_are_no_agreement(): void
    {
        $brand = $this->brandNamed('Holm');
        $this->web['https://holm-group.com/garden'] = $this->web['https://holm-group.com/kitchen'] = [200, '<title>Holm</title>'];
        $this->lookUp(self::answer('holm-group.com/garden', 'DK'), self::answer('holm-group.com/kitchen', 'DK'), $brand);
        $this->assertSame(BrandLookupState::Doubtful, $this->found($brand)->state);
    }

    #[Test]
    public function a_site_refused_in_the_table_of_addresses_is_not_accepted_any_more(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $source = BrandSource::query()->where('host', 'nordotools.com')->sole();
        $page = Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id]);
        app(BrandSourceRegistry::class)->decide($this->actor, $this->workspace, $source, BrandSourceState::Rejected);
        $page->dispatch('brand-lookup-changed')->assertDontSee('acceptFoundSite')->assertSee('acceptFoundCountry');
        app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace);

        $this->assertSame(['SE', null], [$this->brand->refresh()->country_code, $this->brand->website_url]);
        $this->assertFalse($this->confirms('https://nordotools.com/x'));
    }

    #[Test]
    public function a_site_that_does_not_open_or_does_not_name_the_brand_gives_no_logo_and_no_source(): void
    {
        $this->web['https://other.com'] = [200, '<title>Other company</title><a href="/"><img src="/logo.png"></a>'];
        $this->web['https://other.com/logo.png'] = [200, self::png(200, 50)];
        $this->checks['https://other.com'] = ['no', 'Музика'];
        $this->lookUp(self::answer('other.com', 'SE'), self::answer('closed.com', 'SE'));

        $this->assertFalse($this->found()->is_certain);
        $this->assertSame([], $this->found()->logos);
        $this->assertSame(0, BrandSource::query()->count());
    }

    #[Test]
    public function what_a_person_filled_or_refused_stays(): void
    {
        $this->brand = app(BrandManager::class)->update($this->actor, $this->workspace, $this->brand, ['name' => $this->brand->name, 'country_code' => 'NO']);
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $service = app(BrandLookupService::class);
        $service->refuse($this->actor, $this->workspace, $this->brand, ['website_url' => 'https://nordotools.com']);
        $service->accept($this->actor, $this->workspace, $this->brand);

        $this->assertSame(['NO', null], [$this->brand->refresh()->country_code, $this->brand->website_url]);
        $this->assertSame(['rejected'], BrandSource::query()->distinct()->pluck('state')->map->value->all());

        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $service->accept($this->actor, $this->workspace, $this->brand);
        $this->assertNull($this->brand->refresh()->website_url, 'A refused value is not proposed again.');
        $this->assertSame([], $this->found()->logos);
        $this->assertFalse($this->confirms('https://nordotools.com/x'));
    }

    #[Test]
    public function a_known_brand_is_searched_without_paying_and_one_failed_model_is_no_failure(): void
    {
        app(BrandManager::class)->update($this->actor, $this->workspace, $this->brand, ['name' => $this->brand->name, 'country_code' => 'SE', 'website_url' => 'nordotools.com', 'site_takes_facts' => true]);
        $this->lookUp();
        $this->assertSame([0, 0], [$this->paid, $this->checked]);
        $this->assertCount(2, $this->found()->logos);
        $this->assertTrue($this->confirms('https://nordotools.com/x'));

        $other = $this->brandNamed('Holm');
        $this->web['https://holm.dk'] = [200, '<title>Holm</title>'];
        $this->lookUp(AiFailure::Overloaded, self::answer('holm.dk', 'DK'), $other);
        $this->assertSame(BrandLookupState::Doubtful, $this->found($other)->state);

        $third = $this->brandNamed('Third');
        $this->lookUp(AiFailure::BudgetExceeded, AiFailure::BudgetExceeded, $third);
        $this->assertSame([BrandLookupState::Failed, AiFailure::BudgetExceeded], [$this->found($third)->state, $this->found($third)->failure]);
    }

    #[Test]
    public function a_brand_in_work_is_not_taken_or_paid_twice_and_companies_are_apart(): void
    {
        $service = app(BrandLookupService::class);
        $this->assertSame(1, $service->start($this->actor, $this->workspace, [$this->brand]));
        $this->assertSame(0, $service->start($this->actor, $this->workspace, [$this->brand]));
        Queue::assertPushed(LookUpBrandJob::class, 1);

        $this->answers = [self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE')];
        $service->run($this->workspace, $this->brand->id);
        $service->run($this->workspace, $this->brand->id);
        $this->assertSame(2, $this->paid);

        $foreign = Brand::withoutWorkspaceScope()->create(['workspace_id' => $this->otherWorkspace()->id, 'name' => 'Nordo Tools', 'is_active' => true]);
        $service->accept($this->actor, $this->workspace, $this->brand);
        $this->assertFalse(app(BrandSourceRegistry::class)->confirms((string) $foreign->workspace_id, $foreign->id, 'https://nordotools.com'));
        $this->assertFalse(app(BrandSourceRegistry::class)->confirms((string) $foreign->workspace_id, $this->brand->id, 'https://nordotools.com'));
        $this->expectException(AuthorizationException::class);
        $service->start($this->actor, $this->workspace, [$foreign]);
    }

    #[Test]
    public function saving_the_card_never_writes_a_proposal_nobody_accepted(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $logo = collect($this->found()->logos)->firstWhere('format', 'SVG');

        $page = Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])
            ->assertSet('data.country_code', null)->assertSet('data.website_url', null)
            ->assertSee('Обидві моделі назвали цю країну')->assertSee('nordotools.com')
            ->call('chooseFoundLogo', $logo['id'])
            ->set('data.country_code', 'DK')
            ->call('save')->assertHasNoFormErrors();

        $this->brand->refresh();
        $this->assertSame(['DK', null, 'image/png'], [$this->brand->country_code, $this->brand->website_url, $this->brand->logo?->mime_type]);
        $this->assertFalse($this->confirms('https://nordotools.com/x'));
        $this->assertSame([], $this->sites());

        // The proposal beside the field is accepted by its own button, and other fields still wait for «Зберегти».
        $source = BrandSource::query()->where('host', 'nordotools.com')->sole();
        $page->set('data.name', 'Not saved')->call('acceptFoundSite', $source->id, false)->assertSet('data.website_url', 'https://nordotools.com');
        $this->assertSame(['Nordo Tools', 'https://nordotools.com'], [$this->brand->refresh()->name, $this->brand->website_url]);
        $this->assertFalse($this->confirms('https://nordotools.com/x'), 'The site for buyers is not yet a source of characteristics.');
    }

    #[Test]
    public function a_typed_site_says_openly_whether_characteristics_come_from_it(): void
    {
        $save = fn (string $url, bool $facts) => Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])
            ->assertDontSee('Брати з цього сайту характеристики товарів')
            ->set('data.website_url', $url)->assertSee('Брати з цього сайту характеристики товарів')
            ->set('data.site_takes_facts', $facts)->call('save')->assertHasNoFormErrors();

        $save('https://nordotools.com', false);
        $this->assertSame([], $this->sites());
        $save('https://nordotools.de', true);
        $this->assertSame(['nordotools.de'], $this->sites());
        $save('https://nordotools.se', true);
        $this->assertSame(['nordotools.se'], $this->sites(), 'The replaced site was not the right one.');
    }

    #[Test]
    public function models_find_sites_of_categories_and_a_product_takes_the_nearest_one(): void
    {
        $tools = $this->category('Інструменти');
        $drills = $this->category('Перфоратори', $tools);
        $kitchen = $this->category('Кухня');
        $this->product($this->brand, $drills);
        $this->product($this->brand, $kitchen);
        $this->web['https://nordo-kitchen.com'] = [200, '<title>Kitchen</title><h2>Ovens</h2>'];
        $this->web['https://nordo-pro.com'] = [200, '<title>Pro</title><h2>Hammers</h2>'];
        $this->web['https://nordo-music.com'] = [200, '<title>Nordo Tools music</title>'];
        $this->checks = ['https://nordo-kitchen.com' => ['yes', 'Є духовки', [$kitchen->id]], 'https://nordo-pro.com' => ['yes', 'Є перфоратори', [$drills->id]], 'https://nordo-music.com' => ['no', 'Музика']];
        $sites = [['website' => 'nordo-kitchen.com', 'category_ids' => [$kitchen->id]], ['website' => 'nordo-pro.com', 'category_ids' => [$drills->id, 999999]], ['website' => 'nordo-music.com', 'category_ids' => [$kitchen->id]]];
        $this->lookUp(self::answer('nordotools.com', 'SE', $sites), self::answer('nordotools.com', 'SE'));

        $this->assertSame(BrandLookupState::Doubtful, $this->found()->state, 'Sites of categories are looked at by a person.');
        $own = BrandProposals::categorySites($this->brand);
        $this->assertSame(['nordo-kitchen.com' => [$kitchen->id], 'nordo-pro.com' => [$drills->id]], $own->mapWithKeys(fn (BrandSource $source): array => [$source->host => $source->categories->modelKeys()])->all());
        $this->assertSame([], $this->sites($drills), 'Nothing works before it is accepted.');

        $review = Livewire::actingAs($this->actor)->test(BrandReview::class)
            ->assertSee('Різні сайти для категорій')->assertSee('Є перфоратори')->assertSet('site', BrandProposals::commonSites($this->brand)->sole()->id);
        // The operator gives the address to the whole branch.
        $pro = $own->firstWhere('host', 'nordo-pro.com');
        $review->set('categories.'.$pro->id, [(string) $tools->id])->call('save')->assertHasNoErrors()->assertDispatched('brand-reviewed');

        $this->assertSame(['nordo-pro.com'], $this->sites($tools));
        $this->assertSame(['nordo-pro.com'], $this->sites($drills), 'A category below takes the site of the one above.');
        $this->assertSame(['nordo-kitchen.com'], $this->sites($kitchen));
        $this->assertSame(['nordotools.com'], $this->sites($this->category('Інше')));
        $this->assertTrue($this->confirms('https://nordo-pro.com/x', null, $drills));
        $this->assertFalse($this->confirms('https://nordo-kitchen.com/x', null, $drills));
        $this->assertFalse($this->confirms('https://nordotools.com/x', null, $drills));

        // A more exact address wins, and the brand is not paid for again.
        app(BrandSourceRegistry::class)->add($this->actor, $this->workspace, $this->brand, 'nordotools.com/hammers', [$drills->id, $kitchen->id], takesFacts: true);
        $this->assertSame(['nordotools.com/hammers'], $this->sites($drills));
        $this->assertSame(['nordo-kitchen.com', 'nordotools.com/hammers'], collect($this->sites($kitchen))->sort()->values()->all());
        $this->lookUp();
        $this->assertSame(0, $this->paid);
    }

    #[Test]
    public function buyers_of_one_category_see_one_site_and_a_deleted_category_does_not_widen_it(): void
    {
        $kitchen = $this->category('Кухня');
        $registry = app(BrandSourceRegistry::class);
        $registry->add($this->actor, $this->workspace, $this->brand, 'kitchen.com', [$kitchen->id], takesFacts: false, forBuyers: true);
        try {
            $registry->add($this->actor, $this->workspace, $this->brand, 'other-kitchen.com', [$kitchen->id], takesFacts: true, forBuyers: true);
            $this->fail('Two sites for buyers of one category.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('kitchen.com', $exception->getMessage());
        }
        $this->assertSame(1, BrandSource::query()->count());
        $foreign = Category::withoutWorkspaceScope()->create(['workspace_id' => $this->otherWorkspace()->id, 'name' => 'Чужа', 'is_active' => true]);
        $this->assertThrows(fn () => $registry->add($this->actor, $this->workspace, $this->brand, 'x.com', [$foreign->id]), ValidationException::class);

        $kitchen->delete();
        $source = BrandSource::query()->sole();
        $registry->change($this->actor, $this->workspace, $source, [$this->category('Нова')->id], takesFacts: true, forBuyers: true);
        $source->categories()->detach();
        $this->assertSame([], $this->sites());
    }

    #[Test]
    public function a_namesake_of_another_trade_is_shown_and_not_chosen_beforehand(): void
    {
        $this->web['https://nordotools.org'] = [200, '<title>Nordo Tools</title>'];
        $this->checks['https://nordotools.org'] = ['no', 'Медичні послуги'];
        $this->lookUp(self::answer('nordotools.org', 'SE'), self::answer('nordotools.com', 'SE'));
        $this->assertSame('https://nordotools.com', $this->found()->website_url);

        $right = BrandSource::query()->where('host', 'nordotools.com')->sole();
        $review = Livewire::actingAs($this->actor)->test(BrandReview::class)->assertSee('Інша сфера')->assertSee('Медичні послуги')->assertSet('site', null);
        $review->set('site', $right->id)->assertSee('Більше не пропонуватимемо: nordotools.org')->call('save')->assertHasNoErrors();
        $this->assertSame(BrandSourceState::Rejected, BrandSource::query()->where('host', 'nordotools.org')->sole()->state);
        $this->assertTrue($this->confirms('https://nordotools.com/x'));
    }

    #[Test]
    public function a_country_named_by_one_model_is_not_proposed_when_no_site_fits_the_products(): void
    {
        $this->checks['https://nordotools.com'] = ['no', 'Медичні послуги'];
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', ''));
        $this->assertNull($this->found()->country_code);
        $this->assertNull($this->found()->website_url);

        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $this->assertSame('SE', $this->found()->country_code);
    }

    #[Test]
    public function a_decision_is_taken_back_unless_somebody_has_worked_on_the_brand_since(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $list = Livewire::actingAs($this->actor)->test(ListBrands::class)->assertSet('activeTab', 'open')->assertCanSeeTableRecords([$this->brand]);
        $list->assertSee('Моделі згодні щодо країни й сайту. Брендів: 1');
        $accept = fn (): string => app(BrandLookupService::class)->accept($this->actor, $this->workspace, $this->brand);

        $list->call('reviewed', $accept(), 'Nordo Tools')->assertNotified('Nordo Tools збережено');
        $this->assertSame('SE', $this->brand->refresh()->country_code);
        $list->dispatch('brand-take-back');
        $this->assertSame([null, null], [$this->brand->refresh()->country_code, $this->brand->website_url]);
        $this->assertSame([], $this->sites());
        $this->assertSame(BrandLookupState::Certain, $this->found()->state);

        $key = $accept();
        app(BrandManager::class)->update($this->actor, $this->workspace, $this->brand, ['name' => $this->brand->name, 'country_code' => 'FI']);
        $this->assertSame(0, app(BrandLookupService::class)->takeBack($this->actor, $this->workspace, [$key]));
        $this->assertSame('FI', $this->brand->refresh()->country_code);
    }

    #[Test]
    public function buttons_of_the_card_and_the_list_work(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        Livewire::actingAs($this->actor)->test(ListBrands::class)
            ->filterTable('data_state', [BrandLookupState::Doubtful->value])->assertCanNotSeeTableRecords([$this->brand])
            ->filterTable('data_state', [BrandLookupState::Certain->value])->assertCanSeeTableRecords([$this->brand])
            ->callTableAction('review', $this->brand)->assertDispatched('brand-review-open');
        // Like in every list: the row opens the panel, and the panel has the button to the full card.
        Livewire::actingAs($this->actor)->test(BrandReview::class)->call('open', (string) $this->brand->id)
            ->assertSeeHtml('href="'.BrandResource::getUrl('edit', ['record' => $this->brand]).'"')->assertSee(__('brand_card.whole_card'));

        $site = BrandSource::query()->where('host', 'nordotools.com')->sole();
        Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])->call('refuseFoundCountry')->call('refuseFoundSite', $site->id);
        $this->assertSame(BrandLookupState::ChooseLogo, $this->found()->state);
        Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])->call('refuseFoundLogos');
        $this->assertSame(BrandLookupState::Settled, $this->found()->state);

        $kitchen = $this->category('Кухня');
        $this->product($this->brand, $kitchen);
        $source = BrandSource::query()->where('host', 'nordotools.de')->sole();
        $sources = fn () => Livewire::actingAs($this->actor)->test(SourcesRelationManager::class, ['ownerRecord' => $this->brand, 'pageClass' => EditBrand::class])
            ->filterTable('state', array_column(BrandSourceState::cases(), 'value'));
        $sources()->callTableAction('return', $source)->callTableAction('confirm', $source)
            ->callTableAction('add_source', data: ['url' => 'com.ua'])->assertHasTableActionErrors(['url']);
        $this->assertTrue($this->confirms('https://nordotools.de'));
        $sources()->callTableAction('edit_source', $source, ['categories' => [$kitchen->id], 'takes_facts' => true, 'for_buyers' => true])->assertHasNoTableActionErrors();
        $this->assertSame([[], ['nordotools.de']], [$this->sites(), $this->sites($kitchen)]);
        $sources()->callTableAction('reject', $source);
        $this->assertSame([], $this->sites($kitchen));
        $sources()->callTableAction('add_source', data: ['url' => 'https://nordotools.dk', 'takes_facts' => true]);
        $this->assertSame(BrandSourceState::Confirmed, BrandSource::query()->where('host', 'nordotools.dk')->sole()->state);
    }

    #[Test]
    public function a_channel_can_receive_the_country_and_the_site_of_the_category(): void
    {
        $this->seed(FieldDefinitionSeeder::class);
        $kitchen = $this->category('Кухня');
        $inKitchen = $this->product($this->brand, $kitchen);
        $other = $this->product($this->brand, null);
        app(BrandManager::class)->update($this->actor, $this->workspace, $this->brand, ['name' => $this->brand->name, 'country_code' => 'SE', 'website_url' => 'nordotools.com']);
        app(BrandSourceRegistry::class)->add($this->actor, $this->workspace, $this->brand, 'https://www.kitchen.com', [$kitchen->id], takesFacts: false, forBuyers: true);

        $bindings = FieldBinding::query()->whereIn('storage_path', BrandFieldPath::DATA)->with('fieldDefinition')->get();
        $this->assertCount(3, $bindings);
        $values = [];
        foreach (app(ProductExecutionAggregateBuilder::class)->buildForProductIds((string) $this->workspace->id, [$inKitchen->id, $other->id], ['field_mappings' => $bindings->map(fn (FieldBinding $binding): array => ['field_binding_id' => $binding->id])->all()]) as $aggregate) {
            foreach ($aggregate->productValues as $value) {
                $values[$value->internalCode][] = $value->value;
            }
        }
        ksort($values);
        $this->assertSame([
            'brand_country' => ['Швеція', 'Швеція'],
            'brand_product_website' => ['https://www.kitchen.com', 'https://nordotools.com'],
            'brand_website' => ['https://nordotools.com', 'https://nordotools.com'],
        ], $values);
        $this->assertStringContainsString('за категорією «Кухня»', (string) BrandLookupUi::siteForProduct($this->brand->id, $kitchen->id));
        $this->assertStringContainsString('спільний сайт бренду', (string) BrandLookupUi::siteForProduct($this->brand->id, null));
    }

    /** @return array<string, mixed> */
    private static function answer(string $website, string $country, array $categorySites = []): array
    {
        return ['website' => $website, 'country_code' => $country, 'category_sites' => $categorySites];
    }

    private function category(string $name, ?Category $parent = null): Category
    {
        return Category::query()->create(['name' => $name, 'parent_id' => $parent?->id, 'is_active' => true]);
    }

    private function product(Brand $brand, ?Category $category): Product
    {
        return Product::query()->create(['name' => 'Товар '.Product::query()->count(), 'sku' => 'T-'.Product::query()->count(), 'brand_id' => $brand->id, 'category_id' => $category?->id, 'is_active' => true]);
    }

    /** @return list<string> */
    private function sites(?Category $category = null): array
    {
        return app(BrandSourceRegistry::class)->sites((string) $this->workspace->id, $this->brand->id, $category?->id);
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 5, 5, 40, 40, 0xCC0000);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function brandNamed(string $name): Brand
    {
        return app(BrandManager::class)->create($this->actor, $this->workspace, $name);
    }

    private function lookUp(array|AiFailure|null $first = null, array|AiFailure|null $second = null, ?Brand $brand = null): void
    {
        $brand ??= $this->brand;
        $this->answers = array_values(array_filter([$first, $second], static fn ($answer): bool => $answer !== null));
        $this->paid = $this->checked = 0;
        app(BrandLookupService::class)->start($this->actor, $this->workspace, [$brand]);
        app(BrandLookupService::class)->run($this->workspace, $brand->id);
    }

    private function found(?Brand $brand = null): BrandLookup
    {
        return BrandLookup::query()->where('brand_id', ($brand ?? $this->brand)->id)->sole();
    }

    private function confirms(string $url, ?Brand $brand = null, ?Category $category = null): bool
    {
        return app(BrandSourceRegistry::class)->confirms((string) $this->workspace->id, ($brand ?? $this->brand)->id, $url, $category?->id);
    }
}
