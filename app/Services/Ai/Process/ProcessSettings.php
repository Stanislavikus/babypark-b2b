<?php

namespace App\Services\Ai\Process;

/** Settings of one content process: the built-in standard, its stored shape and who may change what. */
interface ProcessSettings
{
    /** Stored with every version. */
    public static function process(): string;

    /** @return array<string, mixed> */
    public static function defaults(): array;

    /** @return list<string> settings changed only in the platform standard */
    public static function platformOnly(): array;

    /**
     * Brings form or stored input to one shape, so that equal settings always compare as equal.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array;
}
