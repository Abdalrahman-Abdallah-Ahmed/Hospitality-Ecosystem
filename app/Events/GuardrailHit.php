<?php

namespace App\Events;

use App\Ai\Guardrails\GuardAction;
use App\Ai\Guardrails\GuardCheck;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A guard check acted on an agent turn (spec 042, FR-016): recorded on the
 * turn's AI run entry, and in an evaluation run's turn record. It carries
 * no message or reply text, by design.
 */
class GuardrailHit
{
    use Dispatchable;

    public function __construct(
        public readonly GuardCheck $check,
        public readonly GuardAction $action,
        public readonly bool $failed = false,
    ) {}

    /**
     * @return array{check: string, side: string, action: string, failed?: true}
     */
    public function toArray(): array
    {
        return [
            'check' => $this->check->value,
            'side' => $this->check->side()->value,
            'action' => $this->action->value,
            ...($this->failed ? ['failed' => true] : []),
        ];
    }
}
