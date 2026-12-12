<?php

namespace App\Evals\Checks;

use App\Evals\Cases\EvalCase;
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
            'approval_requested' => $this->result(
                $turns,
                collect($turn->pendingApprovals)->contains('name', $tool),
                "{$tool} waiting for confirmation",
                'waiting: '.(collect($turn->pendingApprovals)->pluck('name')->implode(', ') ?: 'nothing'),
            ),
            'no_tools' => $this->result($turns, $calls === [], 'no tool called', 'called: '.$called),
        };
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
