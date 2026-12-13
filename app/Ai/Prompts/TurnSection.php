<?php

namespace App\Ai\Prompts;

use Illuminate\Support\Str;

/**
 * A section whose name is its class name in snake case: `KnowledgeCitation`
 * is `knowledge_citation`. It applies to every turn unless it says
 * otherwise; a conditional section overrides appliesTo().
 */
abstract class TurnSection implements Section
{
    public function name(): string
    {
        return Str::snake(class_basename(static::class));
    }

    public function appliesTo(object $state): bool
    {
        return true;
    }
}
