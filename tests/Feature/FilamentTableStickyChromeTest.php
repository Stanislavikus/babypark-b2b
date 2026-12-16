<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Models\Product;
use App\Models\User;
use App\Models\Workspace;
use App\Support\FilamentTableToolbar;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentTableStickyChromeTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_table_configure_using_marks_tables_for_sticky_chrome(): void
    {
        $admin = User::query()->create([
            'name' => 'Sticky Chrome Admin',
            'email' => 'sticky-chrome-admin@babypark.ua',
            'password' => 'password',
            'role' => UserRole::Admin,
            'is_active' => true,
        ]);

        Product::query()->create([
            'workspace_id' => Workspace::query()->where('is_default', true)->sole()->id,
            'onec_guid' => Str::uuid()->toString(),
            'sku' => 'STICKY-CHROME-SKU',
            'name' => 'Sticky Chrome Product',
            'is_active' => true,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $component = Livewire::actingAs($admin)->test(ListProducts::class);
        $classAttribute = (string) $component->instance()->getTable()->getExtraAttributeBag()->get('class');

        $this->assertStringContainsString(
            FilamentTableToolbar::STICKY_CHROME_TABLE_CLASS,
            $classAttribute,
            'Global Table::configureUsing must mark every table for shared sticky chrome CSS.',
        );

        $component->assertSeeHtml('bp-ta-sticky-chrome');
    }

    public function test_table_toolbar_overrides_raise_sticky_chrome_z_index_when_modal_open(): void
    {
        $html = view('filament.partials.table-toolbar-overrides')->render();

        $this->assertStringContainsString('.bp-ta-sticky-chrome', $html);
        $this->assertStringContainsString(':has(.fi-modal.fi-modal-open)', $html);
        $this->assertStringContainsString('z-index: 50', $html);
    }
}
