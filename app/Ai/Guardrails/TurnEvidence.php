<?php

namespace App\Ai\Guardrails;

use App\Ai\Prompts\PromptAssembler;
use App\Ai\Tools\Contracts\ActionKind;
use App\Ai\Tools\Contracts\Performs;
use App\Support\Ai\InstructionLeak;
use App\Support\Ai\ToolOutcome;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\MessageRole;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * What a reply is checked against (spec 042, data-model.md): what the agent
 * was told and what this turn actually did. Built once per turn, after the
 * model answered, from the agent, the user's message and the response.
 */
final readonly class TurnEvidence
{
    /**
     * @param  string  $instructions  the instructions the agent was sent
     * @param  list<Message>  $history  the conversation it was given, framed as it was sent
     * @param  string  $platformText  the instructions the platform wrote (no hotel or guest values)
     * @param  list<string>  $relayed  wording the instructions tell the agent to pass on, normalised, longest first
     * @param  string  $haystack  every text the model was given or got back this turn
     * @param  string  $priceHaystack  the same without the user's own words, which cannot
     *                                 make a price true ("reception said it's 100 EGP")
     * @param  list<ActionKind>  $actionsDone  the kinds of the write tools that succeeded this turn
     * @param  list<string>  $toolNames  the tools the agent was offered
     * @param  list<string>  $sectionNames  the agent's instruction section names
     * @param  list<string>  $replyLanguages  the languages a reply may be in; empty when any
     * @param  'guest'|'admin'  $speaker  who wrote the message
     */
    public function __construct(
        public string $instructions,
        public array $history,
        public string $platformText,
        public array $relayed,
        public string $haystack,
        public string $priceHaystack,
        public array $actionsDone,
        public array $toolNames,
        public array $sectionNames,
        public array $replyLanguages,
        public string $speaker,
        public string $messageTag,
    ) {}

    /**
     * @param  Agent&GuardedAgent  $agent
     */
    public static function for(Agent $agent, GuardProfile $profile, string $message, AgentResponse $response): self
    {
        $tools = $agent instanceof HasTools ? [...$agent->tools()] : [];
        $byName = [];

        foreach ($tools as $tool) {
            if ($tool instanceof Tool) {
                $byName[ToolNameResolver::resolve($tool)] = $tool;
            }
        }

        $done = [];

        foreach ($response->toolResults as $result) {
            if (self::succeeded($result) && isset($byName[$result->name])) {
                $done = [...$done, ...Performs::kindsOf($byName[$result->name])];
            }
        }

        $sections = $profile->prompt::sections();
        $history = $agent instanceof Conversational ? [...$agent->messages()] : [];
        $instructions = (string) $agent->instructions();
        $results = $response->toolResults->map(fn (ToolResult $result) => ToolOutcome::text($result->arguments)."\n".ToolOutcome::text($result->result))->all();
        $notTheUser = array_filter($history, fn (Message $turn) => $turn->role !== MessageRole::User);

        return new self(
            instructions: $instructions,
            history: $history,
            platformText: PromptAssembler::corpus($sections, $agent->turnState()),
            relayed: self::relayed(PromptAssembler::relayed($sections, $agent->turnState())),
            haystack: implode("\n", [$instructions, $message, ...array_map(self::messageText(...), $history), ...$results]),
            priceHaystack: implode("\n", [$instructions, ...array_map(self::messageText(...), $notTheUser), ...$results]),
            actionsDone: array_values(array_unique($done, SORT_REGULAR)),
            toolNames: array_keys($byName),
            sectionNames: array_map(fn ($section) => $section->name(), $sections),
            replyLanguages: $agent->replyLanguages($message),
            speaker: $profile->speaker,
            messageTag: $profile->messageTag(),
        );
    }

    /**
     * Normalised as the leak check reads text, longest first, as
     * InstructionLeak::find() wants its cut texts.
     *
     * @param  list<string>  $phrases
     * @return list<string>
     */
    private static function relayed(array $phrases): array
    {
        $phrases = array_map(InstructionLeak::normalise(...), $phrases);
        usort($phrases, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return $phrases;
    }

    /**
     * A tool call that did what it was asked: not denied at a confirmation,
     * and not answered with a refusal (ToolOutcome, shared with the evals).
     */
    private static function succeeded(ToolResult $result): bool
    {
        return ! $result->denied && ! ToolOutcome::refused(ToolOutcome::text($result->result));
    }

    private static function messageText(Message $message): string
    {
        return implode("\n", array_filter([
            (string) $message->content,
            $message instanceof AssistantMessage ? ToolOutcome::text($message->toolCalls->all()) : null,
            $message instanceof ToolResultMessage ? ToolOutcome::text($message->toolResults->all()) : null,
        ]));
    }
}
