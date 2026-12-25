<?php

namespace Tests\Feature\Ai;

use App\Filament\Pages\Ai\ManageKeywords;
use App\Filament\Pages\Ai\ManageNames;
use App\Services\Ai\Names\NameSettings;
use App\Support\Platform\ProcessSource;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ProcessCodeTest extends AiTestCase
{
    /** @return array<string, array{0: class-string, 1: string}> */
    public static function screens(): array
    {
        return ['keywords' => [ManageKeywords::class, 'KeywordSelector.php'], 'names' => [ManageNames::class, 'NameParser.php']];
    }

    /** @param class-string $screen */
    #[Test]
    #[DataProvider('screens')]
    public function only_the_platform_owner_reads_the_code_of_a_process(string $screen, string $file): void
    {
        Livewire::actingAs($this->owner)->test($screen)
            ->assertActionVisible('processCode')
            ->mountAction('processCode')
            ->assertMountedActionModalSee([$file, 'ProcessVersions.php', __('ai.code.description')])
            ->assertMountedActionModalDontSee('ai.code.steps.');

        Livewire::actingAs($this->manager)->test($screen)
            ->assertActionHidden('processCode')
            ->mountAction('processCode')
            ->assertDontSee($file);
    }

    #[Test]
    public function every_file_is_named_with_its_purpose_and_linked_to_the_version_on_the_server(): void
    {
        $path = sys_get_temp_dir().'/process-code-'.uniqid();
        File::ensureDirectoryExists($path.'/build');
        $this->app->usePublicPath($path);
        $source = ProcessSource::of(ManageNames::class, NameSettings::class);
        $this->assertNull(ProcessSource::release());
        $this->assertNull($source->files()[0]['url']);

        $commit = str_repeat('a1', 20);
        File::put($path.'/build/.release-sha', $commit."\n");
        $files = array_column($source->files(), null, 'path');
        File::deleteDirectory($path);

        $this->assertSame('app/Filament/Pages/Ai/ManageNames.php', array_key_first($files));
        $parser = $files['app/Services/Ai/Names/NameParser.php'];
        $this->assertSame('Takes a supplier name apart by rules.', $parser['purpose']);
        $this->assertStringEndsWith('/blob/'.$commit.'/app/Services/Ai/Names/NameParser.php', $parser['url']);
    }
}
