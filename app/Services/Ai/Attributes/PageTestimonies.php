<?php

namespace App\Services\Ai\Attributes;

use App\Models\ProductCharacteristicPage;
use App\Models\Workspace;

/**
 * Keeps what every page has said about a product. A search begins with all of it and adds its own pages, so the answer depends on
 * neither the order of the searches nor the pages the last one happened to find, and a new rule is applied without a new search.
 */
final class PageTestimonies
{
    public function __construct(private readonly ResearchMemory $memory) {}

    /** A page is opened again, free of charge, only for characteristics it was not asked about or when quotes are checked in a new way. */
    public function recall(Workspace $workspace, ResearchCase $case): void
    {
        if ($case->subject->productId === null) {
            return;
        }
        $rows = ProductCharacteristicPage::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('product_id', $case->subject->productId)
            ->where('identity', $case->subject->identity())->orderBy('created_at')->orderBy('id')->get();
        $fields = array_column($case->fields, null, 'code');
        foreach ($rows as $row) {
            $provable = array_filter($fields, static fn (AttributeField $field): bool => $row->role->proves($case->passports[$field->code]->evidence));
            $asked = array_filter($row->asked, static fn (string $reading, string $code): bool => ! isset($fields[$code]) || ProofRules::reading($fields[$code]) === $reading, ARRAY_FILTER_USE_BOTH);
            $mustOpen = array_diff_key($provable, $asked) !== [];
            $stated = [];
            foreach ($row->stated as $said) {
                $field = $fields[$said['field']] ?? null;
                if ($field !== null && ! isset($asked[$field->code]) && isset($row->asked[$field->code])) {
                    continue;
                }
                if ($field !== null && ($said['checked'] ?? null) !== ProofRules::checking($field)) {
                    $mustOpen = true;
                    unset($said['proof'], $said['is_said']);
                }
                // The name of an option depends on the language of the one who started the search.
                $stated[] = [...$said, 'value' => $field?->options[$said['option'] ?? ''] ?? $said['value']];
            }
            $case->recall($row->model, ['url' => $row->url, 'name' => $row->name, 'role' => $row->role], $asked, $stated, $mustOpen ? $this->memory->page($workspace, $row->url) : null);
        }
    }

    public function keep(Workspace $workspace, ResearchCase $case): void
    {
        if ($case->subject->productId === null) {
            return;
        }
        $identity = $case->subject->identity();
        foreach ($case->testimonies() as $url => $page) {
            ProductCharacteristicPage::withoutWorkspaceScope()->updateOrCreate(
                ['workspace_id' => $workspace->id, 'product_id' => $case->subject->productId, 'identity' => $identity, 'url_hash' => sha1($url)],
                ['url' => $url, 'name' => $page['name'], 'role' => $page['role'], 'model' => mb_substr($case->named(), 0, 255), 'asked' => $page['asked'], 'stated' => $page['stated']],
            );
        }
    }
}
