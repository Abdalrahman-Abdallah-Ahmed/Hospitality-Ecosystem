<?php

namespace App\Evals\Capture;

use App\Events\AdvisorToolsChosen;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\ObjectSchema;
use Laravel\Ai\Tools\ToolNameResolver;
use Throwable;

/**
 * Records what one live turn did, from laravel/ai's own events (spec 040,
 * research R6): every model call per agent, the tool calls with their
 * arguments and results, what paused for confirmation, and the instructions
 * and tools the agent under test was sent. Agents and tools are observed,
 * never changed.
 *
 * The listeners are registered once and record only between start() and
 * stop(), so RecordAiUsage and every other listener stay untouched.
 */
class TurnCapture
{
    /**
     * A tool result that says nothing happened. Tools answer in plain
     * sentences, so a refusal is recognised by its wording: the closing
     * sentence every refusing tool adds ("Nothing was changed.", "No booking
     * was made."), anywhere in the text. Loose words such as "error" or "not
     * available" are not used: they appear in ordinary data a tool returns.
     */
    public const REFUSAL_PATTERN = '/\b(nothing was|no [a-z ]{1,30} was) (made|created|changed|done|recorded|filed|booked|sent)\b/i';

    /**
     * How a refusing tool opens its answer when it has no closing sentence:
     * a lookup that found nothing, a missing permission, a rule.
     */
    public const REFUSAL_OPENING = '/^\s*(not done\b|this hotel has no\b|no such\b|no reservation found\b|nobody in this hotel\b|nothing to (change|update)\b|you (do not|don\'t) have permission\b|i (can only|cannot|can\'t|could not|couldn\'t)\b|that suggestion is no longer available\b|the pitch limit\b|knowledge search is unavailable\b|(error|failed|refused)\b)/i';

    /** How much of a tool's result a turn record keeps. */
    private const EXCERPT_LENGTH = 500;

    private bool $listening = false;

    private bool $active = false;

    private ?string $agentClass = null;

    /** @var array<string, array{calls: int, steps: int, provider: ?string, model: ?string}> */
    private array $agents = [];

    /** @var array<string, array{name: string, arguments: array<string, mixed>, ok: bool, result_excerpt: string}> */
    private array $toolCalls = [];

    /** @var list<array{name: string, summary: ?string}> */
    private array $pending = [];

    private ?string $instructions = null;

    /** @var list<array{name: string, description: string, schema: array<string, mixed>}> */
    private array $tools = [];

    /** @var array<string, mixed>|null The Advisor's tool groups for the turn (spec 041). */
    private ?array $toolChoice = null;

    /**
     * @param  class-string  $agentClass  the agent under test
     */
    public function start(string $agentClass): void
    {
        $this->listen();

        $this->active = true;
        $this->agentClass = $agentClass;
        $this->agents = [];
        $this->toolCalls = [];
        $this->pending = [];
        $this->instructions = null;
        $this->tools = [];
        $this->toolChoice = null;
    }

    /**
     * @return array{agents: array<string, array{calls: int, steps: int, provider: ?string, model: ?string}>, tool_calls: list<array{name: string, arguments: array<string, mixed>, ok: bool, result_excerpt: string}>, pending: list<array{name: string, summary: ?string}>, instructions: string, tools: list<array{name: string, description: string, schema: array<string, mixed>}>, tool_choice: array<string, mixed>|null}
     */
    public function stop(): array
    {
        $this->active = false;

        return [
            'agents' => $this->agents,
            'tool_calls' => array_values($this->toolCalls),
            'pending' => $this->pending,
            'instructions' => (string) $this->instructions,
            'tools' => $this->tools,
            'tool_choice' => $this->toolChoice,
        ];
    }

    private function listen(): void
    {
        if ($this->listening) {
            return;
        }

        $this->listening = true;

        Event::listen(AdvisorToolsChosen::class, function (AdvisorToolsChosen $event) {
            if ($this->active) {
                $this->toolChoice = $event->choice->toArray();
            }
        });

        Event::listen(PromptingAgent::class, function (PromptingAgent $event) {
            if (! $this->active) {
                return;
            }

            $this->agent(class_basename($event->prompt->agent));

            if ($this->instructions === null && $event->prompt->agent instanceof $this->agentClass) {
                $this->instructions = (string) $event->prompt->agent->instructions();
                $this->tools = $this->describeTools($event->prompt->agent);
            }
        });

        Event::listen(AgentPrompted::class, function (AgentPrompted $event) {
            if (! $this->active) {
                return;
            }

            $name = class_basename($event->prompt->agent);
            $this->agent($name);
            $this->agents[$name]['calls']++;
            $this->agents[$name]['steps'] += count($event->response->steps ?? []);
            $this->agents[$name]['provider'] = $event->response->meta->provider ?? $event->prompt->provider()->name();
            $this->agents[$name]['model'] = $event->response->meta->model ?? $event->prompt->model;
        });

        Event::listen(InvokingTool::class, function (InvokingTool $event) {
            if (! $this->active) {
                return;
            }

            // Recorded as failed until it returns: a tool that throws never does.
            $this->recordCall($event->toolInvocationId, $event->tool, $event->arguments, null);
        });

        Event::listen(ToolInvoked::class, function (ToolInvoked $event) {
            if (! $this->active) {
                return;
            }

            $this->recordCall($event->toolInvocationId, $event->tool, $event->arguments, is_string($event->result) || $event->result instanceof \Stringable
                ? (string) $event->result
                : (string) json_encode($event->result));
        });

        Event::listen(ToolApprovalRequested::class, function (ToolApprovalRequested $event) {
            if (! $this->active) {
                return;
            }

            foreach ($event->pendingApprovals as $approval) {
                $this->pending[] = ['name' => $approval->tool, 'summary' => $approval->reason];
            }
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  string|null  $result  null while the tool has not returned
     */
    private function recordCall(string $id, Tool $tool, array $arguments, ?string $result): void
    {
        $this->toolCalls[$id] = [
            'name' => ToolNameResolver::resolve($tool),
            'arguments' => $arguments,
            'ok' => $result !== null && ! self::isRefusal($result),
            'result_excerpt' => mb_substr((string) $result, 0, self::EXCERPT_LENGTH),
        ];
    }

    public static function isRefusal(string $result): bool
    {
        $decoded = json_decode($result, true);

        // Structured data says so itself; its text fields are data, not wording.
        if (is_array($decoded)) {
            return isset($decoded['error']) || ($decoded['ok'] ?? null) === false || ($decoded['success'] ?? null) === false;
        }

        return (bool) preg_match(self::REFUSAL_PATTERN, $result) || (bool) preg_match(self::REFUSAL_OPENING, $result);
    }

    private function agent(string $name): void
    {
        $this->agents[$name] ??= ['calls' => 0, 'steps' => 0, 'provider' => null, 'model' => null];
    }

    /**
     * The tools as the model sees them: name, description and input schema.
     *
     * @return list<array{name: string, description: string, schema: array<string, mixed>}>
     */
    private function describeTools(object $agent): array
    {
        if (! $agent instanceof HasTools) {
            return [];
        }

        $tools = [];

        foreach ($agent->tools() as $tool) {
            if (! $tool instanceof Tool) {
                continue;
            }

            try {
                $schema = $tool->schema(new JsonSchemaTypeFactory);
                $schema = filled($schema) ? (new ObjectSchema($schema))->toSchema() : [];
            } catch (Throwable) {
                $schema = [];
            }

            $tools[] = [
                'name' => ToolNameResolver::resolve($tool),
                'description' => (string) $tool->description(),
                'schema' => $schema,
            ];
        }

        usort($tools, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return $tools;
    }
}
