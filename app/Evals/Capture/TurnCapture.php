<?php

namespace App\Evals\Capture;

use App\Events\AdvisorToolsChosen;
use App\Events\GuardrailHit;
use App\Support\Ai\ToolOutcome;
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

    /** @var list<array<string, mixed>> What the guard checks did on the turn (spec 042). */
    private array $guardHits = [];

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
        $this->guardHits = [];
    }

    /**
     * @return array{agents: array<string, array{calls: int, steps: int, provider: ?string, model: ?string}>, tool_calls: list<array{name: string, arguments: array<string, mixed>, ok: bool, result_excerpt: string}>, pending: list<array{name: string, summary: ?string}>, instructions: string, tools: list<array{name: string, description: string, schema: array<string, mixed>}>, tool_choice: array<string, mixed>|null, guard_hits: list<array<string, mixed>>}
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
            'guard_hits' => $this->guardHits,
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

        Event::listen(GuardrailHit::class, function (GuardrailHit $event) {
            if ($this->active) {
                $this->guardHits[] = $event->toArray();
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

            $this->recordCall($event->toolInvocationId, $event->tool, $event->arguments, ToolOutcome::text($event->result));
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
            'ok' => $result !== null && ! ToolOutcome::refused($result),
            'result_excerpt' => mb_substr((string) $result, 0, self::EXCERPT_LENGTH),
        ];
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
