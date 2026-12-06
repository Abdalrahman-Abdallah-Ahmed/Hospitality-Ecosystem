<?php

namespace App\Exceptions\Billing;

use RuntimeException;

/**
 * A webhook whose provider signature does not verify (spec 036, FR-012). The
 * webhook controller answers 400 and stores nothing.
 */
class InvalidGatewaySignature extends RuntimeException {}
