<?php

namespace App\Ai\Prompts;

use ReflectionClass;

/**
 * Turns an agent's ordered section list into its instructions for one turn:
 * the sections that apply, in list order, each without its common leading
 * indentation and trimmed, separated by one blank line. A section whose text
 * is empty adds nothing.
 */
final class PromptAssembler
{
    /**
     * @param  list<Section>  $sections
     */
    public static function assemble(array $sections, object $state): string
    {
        return self::join($sections, $state, platformOnly: false);
    }

    /**
     * The part of the instructions the platform wrote: the same assembly
     * without the sections that carry hotel or guest values (#[TurnText]).
     * What the live instruction leak check compares a reply with (spec 042).
     *
     * @param  list<Section>  $sections
     */
    public static function corpus(array $sections, object $state): string
    {
        return self::join($sections, $state, platformOnly: true);
    }

    /**
     * @param  list<Section>  $sections
     */
    private static function join(array $sections, object $state, bool $platformOnly): string
    {
        $parts = [];

        foreach ($sections as $section) {
            if (! $section->appliesTo($state) || ($platformOnly && self::carriesTurnText($section))) {
                continue;
            }

            $text = self::dedent($section->text($state));

            if ($text !== '') {
                $parts[] = $text;
            }
        }

        return implode("\n\n", $parts);
    }

    /**
     * The wording the applying sections tell the agent to pass on (#[Relays]),
     * which the live leak check cuts out (spec 042).
     *
     * @param  list<Section>  $sections
     * @return list<string>
     */
    public static function relayed(array $sections, object $state): array
    {
        $phrases = [];

        foreach ($sections as $section) {
            if ($section->appliesTo($state)) {
                foreach ((new ReflectionClass($section))->getAttributes(Relays::class) as $attribute) {
                    $phrases = [...$phrases, ...$attribute->newInstance()->phrases];
                }
            }
        }

        return $phrases;
    }

    /** @var array<class-string, bool> */
    private static array $turnText = [];

    public static function carriesTurnText(Section $section): bool
    {
        return self::$turnText[$section::class] ??= (new ReflectionClass($section))->getAttributes(TurnText::class) !== [];
    }

    /**
     * The text without the indentation all its non-blank lines share.
     */
    private static function dedent(string $text): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        $indents = [];

        foreach ($lines as $line) {
            if (trim($line) !== '') {
                $indents[] = strlen($line) - strlen(ltrim($line, ' '));
            }
        }

        $common = $indents === [] ? 0 : min($indents);

        return trim(implode("\n", array_map(
            fn (string $line) => rtrim(trim($line) === '' ? '' : substr($line, $common)),
            $lines,
        )));
    }
}
