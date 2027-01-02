<?php

namespace App\Services\Catalog\Classification;

use App\Models\User;
use Illuminate\Support\Str;

/** Who or what puts a product into a category, and whether a person has checked it. Given to `Product::decideCategory()`. */
final readonly class CategoryDecision
{
    private function __construct(
        public CategorySource $source,
        public CategoryState $state,
        public string $cause,
        public ?string $id = null,
        public ?User $actor = null,
        public ?User $originActor = null,
        public ?CategoryRule $rule = null,
    ) {}

    /**
     * A person has chosen or checked the category of this very product.
     *
     * @param  string|null  $id  one id for everything a person has confirmed with one click
     */
    public static function byPerson(User $actor, string $cause, CategorySource $source = CategorySource::Person, ?CategoryRule $rule = null, ?string $id = null): self
    {
        // Demonstration data proves nothing: what a person confirms is their own choice from now on.
        $source = $source === CategorySource::Seed ? CategorySource::Person : $source;

        return new self($source, CategoryState::Verified, $cause, $id ?? (string) Str::uuid(), $actor, rule: $source === CategorySource::Rule ? $rule : null);
    }

    /** A person moved the product without looking at it: a former category returned, a category was removed with all its products. */
    public static function unchecked(User $actor, string $cause): self
    {
        return new self(CategorySource::Person, CategoryState::Unverified, $cause, actor: $actor, originActor: $actor);
    }

    /** A rule has decided. A person who started it has not checked every product. */
    public static function byRule(CategoryRule $rule, string $cause, ?User $startedBy = null): self
    {
        return new self(CategorySource::Rule, CategoryState::Unverified, $cause, originActor: $startedBy, rule: $rule);
    }

    public static function fromSource(string $cause, ?User $startedBy = null): self
    {
        return new self(CategorySource::Source, CategoryState::Unverified, $cause, originActor: $startedBy);
    }

    public static function seed(): self
    {
        return new self(CategorySource::Seed, CategoryState::Unverified, 'seed');
    }

    public static function unknown(): self
    {
        return new self(CategorySource::Unknown, CategoryState::Unverified, 'unknown');
    }

    public static function revoked(User $actor, CategorySource $source, ?CategoryRule $rule): self
    {
        return new self($source, CategoryState::Revoked, 'revoked', (string) Str::uuid(), $actor, rule: $rule);
    }
}
