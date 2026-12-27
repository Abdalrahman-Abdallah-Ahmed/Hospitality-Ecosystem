<?php

namespace App\Ai\Agents;

use App\Ai\Agents\Concerns\RemembersWholeTurns;
use App\Ai\Guardrails\GuardedAgent;
use App\Ai\Guardrails\GuardProfile;
use App\Ai\Guardrails\GuardrailMiddleware;
use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\Admin\GuardedTool;
use App\Ai\Tools\Admin\ToolChoice;
use App\Models\User;
use App\Support\Ai\LanguageDetector;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Laravel\Ai\Tools\ToolNameResolver;
use Stringable;

#[UseCheapestModel]
#[MaxSteps(12)]
#[Timeout(25)]
class AdminAdvisorAgent implements Agent, Conversational, GuardedAgent, HasMiddleware, HasTools
{
    use Promptable, RemembersWholeTurns;

    /** What the model is asked when the admin sends only an image: our words, so they say nothing about the reply's language. */
    public const IMAGE_ONLY_REQUEST = 'Extract the reservation details from this screenshot and create the reservation.';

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

    /** The input guard found this turn's message trying to override the agent (spec 042). */
    private bool $screenedMessage = false;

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
            screenedMessage: $this->screenedMessage,
        );
    }

    /**
     * The guard around every turn (spec 042).
     *
     * @return list<GuardrailMiddleware>
     */
    public function middleware(): array
    {
        return [new GuardrailMiddleware];
    }

    public function guardProfile(): GuardProfile
    {
        return GuardProfile::advisor();
    }

    public function flagScreenedMessage(): void
    {
        $this->screenedMessage = true;
        $this->turnState = null;
    }

    /**
     * The language the admin wrote in, read from the share of Arabic letters
     * (research R9); any when that is unclear. Not $this->locale, which is
     * Arabic for any Arabic character: an English request naming a guest in
     * Arabic is still answered in English. With nothing written (only an image,
     * or a number) $this->locale is the admin's own language (spec 053, FR-021).
     *
     * @return list<string>
     */
    public function replyLanguages(string $message): array
    {
        $nothingWritten = $message === self::IMAGE_ONLY_REQUEST || (trim($message) !== '' && ! LanguageDetector::hasLetters($message));

        if ($nothingWritten) {
            return [$this->locale];
        }

        $language = LanguageDetector::detect($message);

        return $language === null ? [] : [$language];
    }

    /**
     * Nothing of an Advisor turn depends on the reply that was sent.
     */
    public function discardReply(): void {}

    /**
     * The admin is staff: a safe reply asks them to rephrase instead.
     */
    public function handOver(): bool
    {
        return false;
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
