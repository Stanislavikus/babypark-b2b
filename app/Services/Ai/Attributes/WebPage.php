<?php

namespace App\Services\Ai\Attributes;

/** A page of the internet as text, one statement on a line. */
final readonly class WebPage
{
    /** @param list<string> $data what the page states about its product for machines (schema.org) */
    public function __construct(
        public string $title,
        public array $data,
        public string $text,
    ) {}

    public function full(): string
    {
        return implode("\n", array_filter([$this->title, ...$this->data, $this->text], filled(...)));
    }

    /** @return list<string> */
    public function lines(): array
    {
        return explode("\n", $this->full());
    }
}
