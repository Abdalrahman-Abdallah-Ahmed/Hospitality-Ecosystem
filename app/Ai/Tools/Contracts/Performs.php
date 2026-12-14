<?php

namespace App\Ai\Tools\Contracts;

use App\Ai\Tools\Admin\GuardedTool;
use App\Ai\Tools\AuditedTool;
use Attribute;
use Laravel\Ai\Contracts\Tool;
use ReflectionClass;

/**
 * Declares what a write tool does (spec 042, research R7). Metadata only: it
 * changes nothing about the tool. GuardrailInventoryTest fails by name for a
 * WritesData tool without it.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Performs
{
    /** @var list<ActionKind> */
    public readonly array $kinds;

    public function __construct(ActionKind ...$kinds)
    {
        $this->kinds = array_values($kinds);
    }

    /**
     * The kinds the tool declares, looking through the wrappers the agents
     * add (GuardedTool, AuditedTool). Empty for a read tool.
     *
     * @return list<ActionKind>
     */
    public static function kindsOf(Tool $tool): array
    {
        while ($tool instanceof GuardedTool || $tool instanceof AuditedTool) {
            $tool = $tool->inner();
        }

        $attribute = (new ReflectionClass($tool))->getAttributes(self::class)[0] ?? null;

        return $attribute?->newInstance()->kinds ?? [];
    }
}
