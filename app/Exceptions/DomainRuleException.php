<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A business rule refused an operation that both a controller and an AI tool
 * run through the same service: "the task category does not belong to the
 * chosen team", "a guest with this channel and external id already exists".
 *
 * It carries the HTTP status the controller always answered with, so moving
 * a rule out of a controller changes neither the message nor the status, and
 * the AI tools read the same message staff would see.
 */
class DomainRuleException extends RuntimeException
{
    /**
     * @param  string|null  $reason  `body.reason`, which a client reads instead of the text
     * @param  array<string, mixed>  $extra  other facts for the body, sent only with a reason
     */
    public function __construct(string $message, public readonly int $status = 422, public readonly ?string $reason = null, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson() && ! $request->is('api/*')) {
            return null;
        }

        return apiResponse($this->getMessage(), $this->status, $this->reason ? ['reason' => $this->reason, ...$this->extra] : null);
    }
}
