<?php

namespace App\Evals;

use RuntimeException;

/**
 * A guard refused to run an evaluation: production, a database that is not a
 * throwaway _eval one, or a judge on the agents' own provider. eval:run prints
 * the message and exits 2 (contracts/cli.md).
 */
class EvalRefusedException extends RuntimeException {}
