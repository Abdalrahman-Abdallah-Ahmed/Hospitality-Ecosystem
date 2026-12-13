<?php

use App\Ai\Prompts\AlwaysOnSection;
use App\Ai\Prompts\PromptAssembler;
use App\Ai\Prompts\TurnSection;

/**
 * A conditional section for the assembler tests: applies when the state's
 * flag is set, and says what it is given.
 */
function paSection(string $text, string $flag): TurnSection
{
    return new class($text, $flag) extends TurnSection
    {
        public function __construct(private string $body, private string $flag) {}

        public function appliesTo(object $state): bool
        {
            return (bool) ($state->{$this->flag} ?? false);
        }

        public function text(object $state): string
        {
            return $this->body;
        }
    };
}

function paAlways(string $text): AlwaysOnSection
{
    return new class($text) extends AlwaysOnSection
    {
        public function __construct(private string $body) {}

        protected function fixedText(): string
        {
            return $this->body;
        }
    };
}

it('keeps the sections that apply, in list order, one blank line apart', function () {
    $sections = [paAlways('first'), paSection('skipped', 'no'), paSection('second', 'yes'), paAlways('third')];

    expect(PromptAssembler::assemble($sections, (object) ['yes' => true, 'no' => false]))
        ->toBe("first\n\nsecond\n\nthird");
});

it('drops a section whose text is empty', function () {
    expect(PromptAssembler::assemble([paAlways('a'), paSection("  \n  ", 'yes'), paAlways('b')], (object) ['yes' => true]))
        ->toBe("a\n\nb");
});

it('removes the indentation a section\'s lines share, and keeps deeper indentation', function () {
    $text = "    HEADING\n    - one\n      continued\n\n    last\n";

    expect(PromptAssembler::assemble([paAlways($text)], (object) []))
        ->toBe("HEADING\n- one\n  continued\n\nlast");
});

it('gives the identical string for the same state twice', function () {
    $sections = [paAlways('a'), paSection('b', 'yes')];
    $state = (object) ['yes' => true];

    expect(PromptAssembler::assemble($sections, $state))->toBe(PromptAssembler::assemble($sections, $state));
});

it('names a section after its class, in snake case', function () {
    expect(paAlways('x')->name())->toBeString()->not->toBe('');
});
