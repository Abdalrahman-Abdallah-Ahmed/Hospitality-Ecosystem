<?php

namespace App\Ai\Agents;

use App\Ai\Agents\Concerns\RemembersWholeTurns;
use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\Admin\GuardedTool;
use App\Ai\Tools\Admin\ToolChoice;
use App\Models\User;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\ToolNameResolver;
use Stringable;

#[UseCheapestModel]
#[MaxSteps(12)]
#[Timeout(25)]
class AdminAdvisorAgent implements Agent, Conversational, HasTools
{
    use Promptable, RemembersWholeTurns;

    /**
     * @param  bool  $hasImage  the admin's message comes with an image
     * @param  ToolChoice|null  $toolChoice  the tool groups this turn is given (spec 041); null for every tool
     */
    public function __construct(
        public User $user,
        public string $locale = 'en',
        public bool $hasImage = false,
        public ?ToolChoice $toolChoice = null,
    ) {}

    private ?AdvisorTurnState $turnState = null;

    /** @var list<GuardedTool>|null */
    private ?array $tools = null;

    private ?string $toolsConversation = null;

    protected function maxConversationMessages(): int
    {
        return 20;
    }

    /**
     * Get the instructions that the agent should follow: the sections of
     * AdvisorPrompt that apply to this turn (spec 041).
     */
    public function instructions(): Stringable|string
    {
        return AdvisorPrompt::for($this->turnState());
    }

    /**
     * Read once per agent, which is one turn, so every call to
     * instructions() in a turn gives the same text (FR-005).
     */
    public function turnState(): AdvisorTurnState
    {
        return $this->turnState ??= new AdvisorTurnState(
            adminName: (string) $this->user->name,
            hotelName: (string) $this->user->hotel->name,
            today: now($this->user->hotel->timezone ?: config('app.timezone'))->toDateString(),
            locale: $this->locale,
            hasImage: $this->hasImage,
            offeredTools: array_map(fn (Tool $tool) => ToolNameResolver::resolve($tool), [...$this->tools()]),
        );
    }

    /**
     * Get the tools available to the agent: the Admin toolset, each tool
     * behind the guard that checks the acting admin's permission, keeps it in
     * their hotel (which comes from the user, never from the model) and
     * audits its writes. See AdminToolset and GuardedTool.
     *
     * @return Tool[]
     */
    public function tools(): iterable
    {
        // Built once per conversation: the instructions read their names, then
        // the framework sends them on every prompt of the turn.
        $conversation = $this->currentConversation();

        if ($this->tools === null || $this->toolsConversation !== $conversation) {
            $this->tools = AdminToolset::for($this->user, $conversation, $this->locale, $this->toolChoice);
            $this->toolsConversation = $conversation;
        }

        return $this->tools;
    }
}
