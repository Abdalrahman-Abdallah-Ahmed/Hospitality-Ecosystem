<?php

namespace App\Ai\Agents;

use App\Ai\Tools\Admin\ToolGroup;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Reads an admin's message to the Advisor and names the tool groups the
 * turn needs (spec 041, contracts/advisor-tool-groups.md). Nothing else: it
 * sees the admin's messages only, never the hotel's records.
 *
 * Its answer is untrusted: AdvisorToolRouter checks it, and offers every
 * tool when it fails, is invalid or says it is unsure.
 */
#[UseCheapestModel]
#[MaxSteps(1)]
#[Timeout(8)]
class AdvisorToolRouterAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        $groups = collect(ToolGroup::choosable())->map(fn (ToolGroup $group) => "- {$group->value}: {$group->description()}"
            ."\n  e.g. ".implode(' | ', $group->examples()))->implode("\n");

        return <<<PROMPT
            You route a hotel admin's message to the tool groups an assistant needs to act on it. Admins
            write in English or Arabic, often mixed. You are given a few earlier messages for context; route
            the LAST admin message, using the earlier ones to understand follow-ups ("and tomorrow?",
            "do the same for 305").

            The assistant always gets tools to find a guest or a reservation and to search the knowledge
            base; do not name a group for that. The groups you can name:
            {$groups}

            groups: every group the request could need, including what the assistant must look up before
            acting (checking in a guest needs reservations_stays; a task about a room needs
            tasks_maintenance). An empty list is right for greetings, thanks, questions about what the
            assistant can do, and policy questions the knowledge base answers.

            confidence: "high" when you are sure the groups cover the request. "low" when the request is
            vague, spans more than three groups, or you are unsure in any way.
            PROMPT;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'groups' => $schema->array()
                ->items($schema->string()->enum(array_map(fn (ToolGroup $group) => $group->value, ToolGroup::choosable())))
                ->required(),
            'confidence' => $schema->string()->enum(['high', 'low'])->required(),
        ];
    }
}
