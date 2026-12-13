<?php

namespace App\Ai\Tools\Admin;

/**
 * The tool groups one Advisor turn is given (spec 041, data-model.md):
 * either every tool, or the core group plus the groups named. Built only
 * through groups() and all(), so a choice that is not every tool always
 * includes the core group.
 */
final readonly class ToolChoice
{
    /**
     * @param  list<ToolGroup>  $groups  sorted, unique, empty when $all
     * @param  list<string>|null  $classifierGroups  the classifier's own answer, for tracing
     */
    private function __construct(
        public array $groups,
        public bool $all,
        public ToolChoiceReason $reason,
        public ?array $classifierGroups = null,
    ) {}

    /**
     * The core group plus the groups given.
     *
     * @param  iterable<ToolGroup>  $groups
     * @param  list<string>|null  $classifierGroups
     */
    public static function groups(iterable $groups, ToolChoiceReason $reason, ?array $classifierGroups = null): self
    {
        $chosen = [ToolGroup::CORE];

        foreach ($groups as $group) {
            if (! in_array($group, $chosen, true)) {
                $chosen[] = $group;
            }
        }

        usort($chosen, fn (ToolGroup $a, ToolGroup $b) => strcmp($a->value, $b->value));

        return new self($chosen, false, $reason, $classifierGroups);
    }

    /**
     * Every tool: the fall-back when the classifier cannot be trusted.
     *
     * @param  list<string>|null  $classifierGroups
     */
    public static function all(ToolChoiceReason $reason, ?array $classifierGroups = null): self
    {
        return new self([], true, $reason, $classifierGroups);
    }

    /**
     * Whether a tool in these groups is offered.
     *
     * @param  list<ToolGroup>  $toolGroups
     */
    public function includes(array $toolGroups): bool
    {
        if ($this->all) {
            return true;
        }

        foreach ($toolGroups as $group) {
            if (in_array($group, $this->groups, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{groups: list<string>, all: bool, reason: string, classifier_groups: ?list<string>}
     */
    public function toArray(): array
    {
        return [
            'groups' => array_map(fn (ToolGroup $group) => $group->value, $this->groups),
            'all' => $this->all,
            'reason' => $this->reason->value,
            'classifier_groups' => $this->classifierGroups,
        ];
    }
}
