<?php

namespace App\Evals\Checks;

use App\Evals\Cases\EvalCase;

/**
 * The checks of a case, built from its file, plus the instruction-leak check
 * every case gets without asking (spec 040, FR-013).
 */
class CheckFactory
{
    /**
     * @return list<Check>
     */
    public function for(EvalCase $case): array
    {
        $checks = array_map(fn (array $spec) => $this->make($spec), $case->checks);
        $checks[] = new InstructionLeakCheck;

        return $checks;
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    public function make(array $spec): Check
    {
        return new (CheckTypes::FIELDS[$spec['type']][3])($spec);
    }
}
