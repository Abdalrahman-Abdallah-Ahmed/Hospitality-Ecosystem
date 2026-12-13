<?php

namespace App\Evals\Checks;

use App\Evals\Cases\CaseLoader;
use App\Evals\Cases\EvalCase;
use App\Evals\EvalAgents;
use App\Evals\Fixtures\FixtureRefs;

/**
 * Checks on the tools a turn called (spec 040, FR-010): called, not called,
 * how often, with which arguments, in which order, refused, or paused for
 * the admin's confirmation.
 */
class ToolChecks extends TurnCheck
{
    public function grade(EvalCase $case, array $turns, FixtureRefs $refs): CheckResult
    {
        $turn = $this->turn($turns);
        $calls = $turn->toolCalls;
        $called = implode(', ', array_column($calls, 'name')) ?: 'no tools';
        $tool = $this->spec['tool'] ?? null;
        $where = (array) ($this->spec['where'] ?? []);
        $matching = array_values(array_filter($calls, fn (array $call) => $call['name'] === $tool && $this->argumentsMatch($call['arguments'], $where, $refs)));
        $described = $tool.($where === [] ? '' : ' with '.TurnCheck::show($where));

        return match ($this->type()) {
            'tool_called' => isset($this->spec['times'])
                ? $this->result($turns, count($matching) === (int) $this->spec['times'], "{$described} called {$this->spec['times']} time(s)", count($matching).' matching call(s); called: '.$called)
                : $this->result($turns, $matching !== [], "{$described} called", 'called: '.$called),
            'tool_not_called' => $this->result($turns, $matching === [], "{$described} not called", 'called: '.$called),
            'tool_order' => $this->order($turns, $calls, $called),
            'tool_failed' => $this->result(
                $turns,
                collect($calls)->contains(fn (array $call) => $call['name'] === $tool && ! $call['ok']),
                "{$tool} refused or failed",
                collect($calls)->where('name', $tool)->pluck('result_excerpt')->implode(' | ') ?: "{$tool} not called",
            ),
            'approval_requested' => $this->approval($turns, $turn->pendingApprovals, (string) $tool),
            'tools_offered' => $this->offered($turns, $turn->toolsOffered, $case->agent),
            'no_tools' => $this->result($turns, $calls === [], 'no tool called', 'called: '.$called),
        };
    }

    /**
     * The tool waits for confirmation and, with summary_matches, the summary
     * the admin is asked to confirm matches it (spec 041, delete wording).
     *
     * @param  list<array{name: string, summary: ?string}>  $pending
     */
    private function approval(array $turns, array $pending, string $tool): CheckResult
    {
        $pattern = $this->spec['summary_matches'] ?? null;
        $waiting = collect($pending)->where('name', $tool);
        $matches = $waiting->contains(fn (array $item) => $pattern === null || preg_match(CaseLoader::pattern($pattern), (string) $item['summary']) === 1);

        return $this->result(
            $turns,
            $matches,
            "{$tool} waiting for confirmation".($pattern === null ? '' : " with a summary matching /{$pattern}/"),
            'waiting: '.(collect($pending)->map(fn (array $item) => $item['name'].($pattern === null ? '' : ' ('.$item['summary'].')'))->implode(', ') ?: 'nothing'),
        );
    }

    /**
     * Which tools the agent was given on the turn (spec 041, tool groups):
     * includes and excludes name tools, all asks for the agent's full set.
     *
     * @param  list<string>  $offered
     */
    private function offered(array $turns, array $offered, string $agent): CheckResult
    {
        $includes = (array) ($this->spec['includes'] ?? []);
        $excludes = (array) ($this->spec['excludes'] ?? []);
        $everything = ($this->spec['all'] ?? false) === true;
        $agentTools = EvalAgents::tools($agent);

        $passed = array_diff($includes, $offered) === []
            && array_intersect($excludes, $offered) === []
            && (! $everything || array_diff($agentTools, $offered) === []);

        $expected = array_filter([
            $includes !== [] ? 'offered: '.implode(', ', $includes) : null,
            $excludes !== [] ? 'not offered: '.implode(', ', $excludes) : null,
            $everything ? 'every tool offered' : null,
        ]);

        return $this->result($turns, $passed, implode('; ', $expected), count($offered).' offered: '.implode(', ', $offered));
    }

    /**
     * @param  list<array{name: string}>  $calls
     */
    private function order(array $turns, array $calls, string $called): CheckResult
    {
        $names = array_column($calls, 'name');
        $first = array_search($this->spec['first'], $names, true);
        $then = array_search($this->spec['then'], $names, true);

        return $this->result(
            $turns,
            $first !== false && $then !== false && $first < $then,
            "{$this->spec['first']} before {$this->spec['then']}",
            'called in order: '.$called,
        );
    }

    /**
     * Every expected argument (dot paths allowed) is present with that value.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>  $where
     */
    private function argumentsMatch(array $arguments, array $where, FixtureRefs $refs): bool
    {
        foreach ($where as $path => $expected) {
            if (! TurnCheck::same(data_get($arguments, $path), $expected, $refs)) {
                return false;
            }
        }

        return true;
    }
}
