<?php

namespace App\Evals\Checks;

use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;
use App\Evals\Runs\Results\TurnRecord;

/**
 * One deterministic test of what a case's turns did (spec 040, FR-010–FR-013).
 */
interface Check
{
    /**
     * @param  list<TurnRecord>  $turns
     */
    public function grade(EvalCase $case, array $turns, FixtureRefs $refs): CheckResult;
}
