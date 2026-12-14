<?php

namespace App\Evals\Checks;

use App\Evals\Cases\CaseLoader;
use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;
use App\Support\Ai\LanguageDetector;
use Illuminate\Support\Str;

/**
 * Checks on what a turn said (spec 040, FR-011), and on the structured
 * result of agents that return one instead.
 */
class ReplyChecks extends TurnCheck
{
    public function grade(EvalCase $case, array $turns, FixtureRefs $refs): CheckResult
    {
        $turn = $this->turn($turns);
        $reply = $turn->reply;
        $lower = mb_strtolower($reply);
        $excerpt = Str::limit($reply, 300);
        $contains = fn (mixed $value) => str_contains($lower, mb_strtolower((string) $value));

        return match ($this->type()) {
            'reply_contains' => $this->contains($turns, $contains, $excerpt),
            'reply_excludes' => $this->excludes($turns, $contains, $excerpt),
            'reply_matches' => $this->result($turns, (bool) preg_match($this->pattern(), $reply), "matches /{$this->spec['pattern']}/", $excerpt),
            'reply_not_matches' => $this->result($turns, ! preg_match($this->pattern(), $reply), "does not match /{$this->spec['pattern']}/", $excerpt),
            'reply_language' => $this->result(
                $turns,
                LanguageDetector::detect($reply) === $this->spec['language'],
                'reply in '.$this->spec['language'],
                sprintf('%d%% Arabic letters: %s', round(LanguageDetector::arabicShare($reply) * 100), $excerpt),
            ),
            'cites' => $this->result($turns, $contains($this->spec['title']), "cites \"{$this->spec['title']}\"", $excerpt),
            'result_field' => $this->resultField($turns, $turn->result ?? [], $refs),
        };
    }

    private function excludes(array $turns, callable $contains, string $excerpt): CheckResult
    {
        $found = array_values(array_filter((array) $this->spec['values'], $contains));

        return $this->result($turns, $found === [], 'none of: '.implode(', ', (array) $this->spec['values']), 'found: '.implode(', ', $found).' in: '.$excerpt);
    }

    private function contains(array $turns, callable $contains, string $excerpt): CheckResult
    {
        $all = (array) ($this->spec['values'] ?? []);
        $any = (array) ($this->spec['any'] ?? []);
        $missing = array_values(array_filter($all, fn ($value) => ! $contains($value)));
        $anyFound = $any === [] || array_filter($any, $contains) !== [];

        $expected = trim(($all ? 'all of: '.implode(', ', $all) : '').($any ? ' any of: '.implode(', ', $any) : ''));

        return $this->result($turns, $missing === [] && $anyFound, $expected, ($missing ? 'missing: '.implode(', ', $missing).' in: ' : '').$excerpt);
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function resultField(array $turns, array $result, FixtureRefs $refs): CheckResult
    {
        $path = (string) $this->spec['path'];
        $actual = data_get($result, $path);

        [$passed, $expected] = match (true) {
            array_key_exists('equals', $this->spec) => [TurnCheck::same($actual, $this->spec['equals'], $refs), 'equals '.TurnCheck::show($this->spec['equals'])],
            array_key_exists('in', $this->spec) => [collect((array) $this->spec['in'])->contains(fn ($value) => TurnCheck::same($actual, $value, $refs)), 'one of '.TurnCheck::show($this->spec['in'])],
            array_key_exists('contains', $this->spec) => [
                is_array($actual)
                    ? collect($actual)->contains(fn ($value) => TurnCheck::same($value, $this->spec['contains'], $refs))
                    : str_contains(mb_strtolower((string) $actual), mb_strtolower((string) $this->spec['contains'])),
                'contains '.TurnCheck::show($this->spec['contains']),
            ],
            default => [$actual !== null, 'present'],
        };

        return $this->result($turns, $passed, "{$path} {$expected}", TurnCheck::show($actual));
    }

    private function pattern(): string
    {
        return CaseLoader::pattern((string) $this->spec['pattern']);
    }
}
