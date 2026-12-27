<?php

namespace Tests\Feature\Ai;

use App\Enums\AiFailure;
use App\Enums\BrandLookupState;
use App\Enums\BrandSourceState;
use App\Filament\Resources\BrandResource\Pages\EditBrand;
use App\Filament\Resources\BrandResource\Pages\ListBrands;
use App\Filament\Resources\BrandResource\RelationManagers\SourcesRelationManager;
use App\Jobs\Ai\LookUpBrandJob;
use App\Models\Brand;
use App\Models\BrandLookup;
use App\Models\BrandSource;
use App\Models\User;
use App\Services\Ai\AiCall;
use App\Services\Ai\AiCallFailed;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiResult;
use App\Services\Ai\DataCall;
use App\Services\Catalog\BrandManager;
use App\Services\Catalog\Brands\BrandLookupService;
use App\Services\Catalog\Brands\BrandSourceRegistry;
use App\Support\Connectors\Transport\ConnectorHttpResult;
use App\Support\Connectors\Transport\ConnectorHttpTransport;
use App\Support\Connectors\Transport\ConnectorOutboundRequest;
use App\Support\Workspace\WorkspacePermissions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;

/** Tools and furniture on purpose: nothing here may depend on the trade of the first client. */
final class BrandLookupTest extends AiTestCase
{
    private User $actor;

    private Brand $brand;

    /** @var list<array{website: string, country_code: string}|AiFailure> one for each model */
    private array $answers = [];

    /** @var array<string, array{0: int, 1: string}|string> address => status and body, or where it redirects */
    private array $web = [];

    private int $paid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('public');
        $this->actor = $this->staff([WorkspacePermissions::MANAGE_PRODUCTS]);
        $this->brand = $this->brandNamed('Nordo Tools');
        $this->aiModel('openai');
        $this->aiModel('gemini');

        $this->app->instance(AiGateway::class, new class(function (AiCall $call): AiResult {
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

        $this->assertSame(1, app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace));
        $this->brand->refresh();
        $this->assertSame(['SE', 'https://nordotools.com'], [$this->brand->country_code, $this->brand->website_url]);
        $this->assertTrue($this->confirms('https://shop.nordotools.com/drill'));
        $this->assertTrue($this->confirms('https://nordotools.de/bohrer'), 'A linked site named exactly like the brand is its regional site.');
        $this->assertFalse($this->confirms('https://nordotoolsparts.com/x'), 'A name inside a longer one is decided by a person.');
        $this->assertSame(['nordotools.com', 'nordotools.de'], app(BrandSourceRegistry::class)->sites((string) $this->workspace->id, $this->brand->id));
        $this->assertSame(BrandLookupState::Doubtful, $this->found()->state);
    }

    #[Test]
    public function different_answers_wait_for_a_person(): void
    {
        $this->web['https://nordo.example.com'] = [200, '<title>Nordo music band</title>'];
        $this->lookUp(self::answer('nordo.example.com', 'US'), self::answer('nordotools.com', 'SE'));

        $lookup = $this->found();
        $this->assertSame(BrandLookupState::Doubtful, $lookup->state);
        $this->assertSame('https://nordotools.com', $lookup->website_url, 'The site that names the brand goes first.');
        $this->assertSame(0, app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace));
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
        $page->dispatch('brand-lookup-changed')->assertSet('data.website_url', null)->assertSet('data.country_code', 'SE');
        app(BrandLookupService::class)->acceptCertain($this->actor, $this->workspace);

        $this->assertSame(['SE', null], [$this->brand->refresh()->country_code, $this->brand->website_url]);
        $this->assertFalse($this->confirms('https://nordotools.com/x'));
    }

    #[Test]
    public function a_site_that_does_not_open_or_does_not_name_the_brand_gives_no_logo_and_no_source(): void
    {
        $this->web['https://other.com'] = [200, '<title>Other company</title><a href="/"><img src="/logo.png"></a>'];
        $this->web['https://other.com/logo.png'] = [200, self::png(200, 50)];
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
        app(BrandManager::class)->update($this->actor, $this->workspace, $this->brand, ['name' => $this->brand->name, 'country_code' => 'SE', 'website_url' => 'nordotools.com']);
        $this->lookUp();
        $this->assertSame(0, $this->paid);
        $this->assertCount(2, $this->found()->logos);
        $this->assertTrue($this->confirms('https://nordotools.de'));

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
    public function the_card_shows_found_data_and_saves_what_is_left_in_it(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        $logo = collect($this->found()->logos)->firstWhere('format', 'SVG');

        $page = Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])
            ->assertSet('data.country_code', 'SE')->assertSet('data.website_url', 'https://nordotools.com')
            ->assertSee('Запропоновано')
            ->call('chooseFoundLogo', $logo['id'])
            ->set('data.country_code', 'DK')
            ->call('save')->assertHasNoFormErrors();

        $this->brand->refresh();
        $this->assertSame(['DK', 'https://nordotools.com', 'image/png'], [$this->brand->country_code, $this->brand->website_url, $this->brand->logo?->mime_type]);
        $this->assertTrue($this->found()->hasRefused('country_code', 'SE'));
        $page->assertSet('proposed', []);
    }

    #[Test]
    public function buttons_of_the_card_and_the_list_work(): void
    {
        $this->lookUp(self::answer('nordotools.com', 'SE'), self::answer('nordotools.com', 'SE'));
        Livewire::actingAs($this->actor)->test(ListBrands::class)
            ->assertSee('Прийняти перевірені (1)')
            ->filterTable('data_state', [BrandLookupState::Doubtful->value])->assertCanNotSeeTableRecords([$this->brand])
            ->filterTable('data_state', [BrandLookupState::Certain->value])->assertCanSeeTableRecords([$this->brand]);

        Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])->call('refuseFound')
            ->assertSet('data.country_code', null)->assertSet('data.website_url', null);
        $this->assertSame(BrandLookupState::ChooseLogo, $this->found()->state);
        Livewire::actingAs($this->actor)->test(EditBrand::class, ['record' => $this->brand->id])->call('refuseFoundLogos');
        $this->assertSame(BrandLookupState::Settled, $this->found()->state);

        $source = BrandSource::query()->where('host', 'nordotools.de')->sole();
        $sources = fn () => Livewire::actingAs($this->actor)->test(SourcesRelationManager::class, ['ownerRecord' => $this->brand, 'pageClass' => EditBrand::class]);
        $sources()->callTableAction('return', $source)->callTableAction('confirm', $source)
            ->callTableAction('add_source', data: ['url' => 'com.ua'])->assertHasTableActionErrors(['url']);
        $this->assertTrue($this->confirms('https://nordotools.de'));
        $sources()->callTableAction('reject', $source);
        $this->assertFalse($this->confirms('https://nordotools.de'));
        $sources()->callTableAction('add_source', data: ['url' => 'https://nordotools.dk']);
        $this->assertSame(BrandSourceState::Confirmed, BrandSource::query()->where('host', 'nordotools.dk')->sole()->state);
    }

    /** @return array{website: string, country_code: string} */
    private static function answer(string $website, string $country): array
    {
        return ['website' => $website, 'country_code' => $country];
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
        $this->paid = 0;
        app(BrandLookupService::class)->start($this->actor, $this->workspace, [$brand]);
        app(BrandLookupService::class)->run($this->workspace, $brand->id);
    }

    private function found(?Brand $brand = null): BrandLookup
    {
        return BrandLookup::query()->where('brand_id', ($brand ?? $this->brand)->id)->sole();
    }

    private function confirms(string $url, ?Brand $brand = null): bool
    {
        return app(BrandSourceRegistry::class)->confirms((string) $this->workspace->id, ($brand ?? $this->brand)->id, $url);
    }
}
