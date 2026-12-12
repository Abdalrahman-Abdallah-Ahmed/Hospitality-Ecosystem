<?php

namespace App\Evals\Runs\Results;

/**
 * The outcome of a case or of one repetition of it (data-model.md).
 * Within a repetition: errored > failed > passed.
 */
enum Verdict: string
{
    case PASSED = 'passed';
    case FAILED = 'failed';
    case ERRORED = 'errored';
    case SKIPPED = 'skipped';
    case INVALID = 'invalid';
}
