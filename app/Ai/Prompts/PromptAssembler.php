<?php

namespace App\Ai\Prompts;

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
        $parts = [];

        foreach ($sections as $section) {
            if (! $section->appliesTo($state)) {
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
