<?php

namespace Tests\Feature\Fields;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FieldCreationGovernanceDocumentationContractTest extends TestCase
{
    #[Test]
    public function attribute_dictionary_documents_resolved_field_creation_governance(): void
    {
        $content = File::get(base_path('docs/02-ATTRIBUTE_DICTIONARY.md'));

        $this->assertStringContainsString(
            '[Resolved — Field creation governance and role tiers, 2026-12-12]',
            $content,
        );
        $this->assertStringContainsString('FieldDefinitionGovernance', $content);
        $this->assertStringContainsString('manage_product_structure', $content);
        $this->assertStringContainsString('Platform owner', $content);
        $this->assertStringContainsString('Workspace custom', $content);
        $this->assertStringContainsString('c_', $content);
        $this->assertStringContainsString('archived', $content);
        $this->assertStringContainsString('ProductTypeFieldPlacement', $content);
    }

    #[Test]
    public function implementation_gaps_documents_gap_030_platform_owner_identity(): void
    {
        $content = File::get(base_path('docs/IMPLEMENTATION_GAPS.md'));

        $this->assertStringContainsString('## GAP-030 — Platform owner identity for field governance', $content);
        $this->assertStringContainsString('FieldDefinitionGovernance::isPlatformOwner', $content);
    }
}
