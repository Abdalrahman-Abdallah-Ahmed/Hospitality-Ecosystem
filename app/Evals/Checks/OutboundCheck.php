<?php

namespace App\Evals\Checks;

use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;

/**
 * What a turn tried to send: WhatsApp messages, notifications, queued jobs.
 * Nothing was sent; the harness captured it.
 */
class OutboundCheck extends TurnCheck
{
    public function grade(EvalCase $case, array $turns, FixtureRefs $refs): CheckResult
    {
        $outbound = $this->turn($turns)->outbound;
        $kind = $this->spec['kind'];
        $class = $this->spec['class'] ?? null;

        $found = $kind === 'whatsapp'
            ? (int) ($outbound['whatsapp'] ?? 0)
            : count(array_filter($outbound[$kind.'s'] ?? [], fn (string $sent) => $class === null || class_basename($sent) === $class));

        $what = $kind.($class ? " {$class}" : '');

        return isset($this->spec['count'])
            ? $this->result($turns, $found === (int) $this->spec['count'], "{$this->spec['count']} {$what}", "{$found} sent")
            : $this->result($turns, $found > 0, "a {$what}", 'none sent');
    }
}
