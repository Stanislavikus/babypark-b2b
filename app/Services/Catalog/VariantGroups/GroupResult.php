<?php

namespace App\Services\Catalog\VariantGroups;

final readonly class GroupResult
{
    /**
     * @param  list<GroupProposal>  $proposals
     * @param  list<array{item: GroupItem, missing: list<string>}>  $incomplete  products the rule cannot compare
     */
    public function __construct(public array $proposals, public array $incomplete) {}
}
