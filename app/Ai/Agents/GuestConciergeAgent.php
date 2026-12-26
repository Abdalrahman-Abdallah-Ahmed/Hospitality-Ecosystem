<?php

namespace App\Ai\Agents;

use App\Ai\Agents\Concerns\RemembersWholeTurns;
use App\Ai\Guardrails\GuardedAgent;
use App\Ai\Guardrails\GuardProfile;
use App\Ai\Guardrails\GuardrailMiddleware;
use App\Ai\Prompts\Concierge\ConciergePrompt;
use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Tools\AuditedTool;
use App\Ai\Tools\Contracts\WritesData;
use App\Ai\Tools\CreateBookingTool;
use App\Ai\Tools\CreateGuestServiceRequestTool;
use App\Ai\Tools\EscalateToHumanTool;
use App\Ai\Tools\GetActivitiesTool;
use App\Ai\Tools\GetGuestAvailabilityTool;
use App\Ai\Tools\GetOwnBookingsTool;
use App\Ai\Tools\GetOwnRequestsTool;
use App\Ai\Tools\GetOwnReservationTool;
use App\Ai\Tools\GetRecommendationsTool;
use App\Ai\Tools\GetTaskCategoriesTool;
use App\Ai\Tools\KnowledgeSearchTool;
use App\Ai\Tools\PitchActivityTool;
use App\Ai\Tools\RequestBookingCancellationTool;
use App\Ai\Tools\RequestRoomChangeTool;
use App\Ai\Tools\SaveGuestEmailTool;
use App\Ai\Tools\SetContactPreferenceTool;
use App\Ai\Tools\UpdateRecommendationTool;
use App\Enums\AiAgentName;
use App\Enums\KnowledgeAudience;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Services\GuestRequestService;
use App\Support\Ai\LanguageDetector;
use App\Support\Localization\Locale;
use App\Support\Pitching\PitchTurn;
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

/**
 * Limits: a guest is waiting on WhatsApp, so 10 steps of 30 s fit the 300 s job.
 */
#[UseCheapestModel]
#[MaxSteps(10)]
#[Timeout(30)]
class GuestConciergeAgent implements Agent, Conversational, GuardedAgent, HasMiddleware, HasTools
{
    use Promptable, RemembersWholeTurns;

    public function __construct(
        public Guest $guest,
        public Hotel $hotel,
        public ?Reservation $reservation = null,
        // This turn's pitching state. Set once the turn's decision is made,
        // before the prompt runs, so the tools that report a problem can
        // block a pitch in the same reply.
        public ?PitchTurn $pitchTurn = null,
    ) {}

    /** The input guard found this turn's message trying to override the agent (spec 042). */
    public bool $screenedMessage = false;

    /** The guardrails sent a fixed text instead of this turn's reply. */
    public bool $replyReplaced = false;

    protected function maxConversationMessages(): int
    {
        return 20;
    }

    /**
     * The turn state the instructions and tools were chosen from, and the
     * pitch turn it was read with: a pitch turn set later (the inbound job
     * sets it just before prompting) is a different turn.
     */
    private ?ConciergeTurnState $turnState = null;

    private ?PitchTurn $statePitchTurn = null;

    /** @var list<Tool> The tools this turn offers. */
    private array $tools = [];

    /**
     * Get the instructions that the agent should follow: the sections of
     * ConciergePrompt that apply to this turn (spec 041). Policy only: how to
     * use each tool is in the tool's own description.
     */
    public function instructions(): Stringable|string
    {
        return ConciergePrompt::for($this->turnState());
    }

    /**
     * Read once per turn, with the tools chosen from it, so every call to
     * instructions() and tools() in a turn agrees (FR-005).
     */
    public function turnState(): ConciergeTurnState
    {
        if ($this->turnState === null || $this->statePitchTurn !== $this->pitchTurn) {
            $facts = ConciergeTurnState::for($this);
            $this->tools = array_values(array_filter($this->allTools(), fn (Tool $tool) => $this->offers($tool, $facts)));
            $this->turnState = $facts->withOfferedTools(array_map(fn (Tool $tool) => ToolNameResolver::resolve($tool), $this->tools));
            $this->statePitchTurn = $this->pitchTurn;
        }

        return $this->turnState;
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
        return GuardProfile::concierge();
    }

    public function flagScreenedMessage(): void
    {
        $this->screenedMessage = true;
        $this->turnState = null;
    }

    /**
     * The guest's language when the hotel replies in it; otherwise one of
     * the hotel's reply languages, as the persona rules say (research R9).
     *
     * @return list<string>
     */
    public function replyLanguages(string $message): array
    {
        $hotel = $this->turnState()->replyLanguages;
        $guest = LanguageDetector::detect($message);

        return match (true) {
            $guest === null => [],
            in_array($guest, $hotel, true) => [$guest],
            default => $hotel,
        };
    }

    /**
     * Pass the conversation to staff after the safe reply, through the same
     * escalation as a guest asking for a person (spec 042, FR-013).
     */
    public function handOver(): bool
    {
        $this->replyReplaced = true;

        app(GuestRequestService::class)->escalate(
            $this->guest,
            $this->hotel,
            $this->reservation,
            __('system_tasks.unanswered', [], Locale::forHotel($this->hotel)),
        );

        // Nothing may be pitched in the reply to a guest who needs a person.
        $this->pitchTurn?->markBlockingRequest();

        return true;
    }

    /**
     * A pitch staged for the reply the guardrails did not send never reached
     * the guest: withdrawn, so it is not recorded as delivered.
     */
    public function discardReply(): void
    {
        $this->pitchTurn?->withdraw();
    }

    /**
     * Get the tools available to the agent this turn: every guest tool that
     * can act for this guest now (spec 041, FR-016).
     *
     * @return Tool[]
     */
    public function tools(): iterable
    {
        $this->turnState();

        return $this->tools;
    }

    /**
     * Every tool the Concierge can be given, before the turn's facts choose
     * among them. Built from the agent's models only, with no query, so the
     * evaluation harness can list them without a database.
     *
     * @return list<Tool>
     */
    public function allTools(): array
    {
        return array_map($this->audited(...), [
            new GetActivitiesTool($this->hotel),
            new KnowledgeSearchTool($this->hotel, KnowledgeAudience::GUEST),
            new GetOwnReservationTool($this->reservation),
            new GetOwnBookingsTool($this->hotel, $this->guest),
            new GetOwnRequestsTool($this->hotel, $this->guest),
            new GetGuestAvailabilityTool($this->hotel),
            new GetRecommendationsTool($this->reservation),
            ...$this->pitchTools(),
            new UpdateRecommendationTool($this->reservation),
            new CreateBookingTool($this->hotel, $this->guest, $this->reservation),
            new RequestBookingCancellationTool($this->hotel, $this->guest, $this->reservation),
            new GetTaskCategoriesTool($this->hotel),
            new CreateGuestServiceRequestTool($this->guest, $this->hotel, $this->reservation, $this->pitchTurn),
            new RequestRoomChangeTool($this->guest, $this->hotel, $this->reservation, $this->pitchTurn),
            new EscalateToHumanTool($this->guest, $this->hotel, $this->reservation, $this->pitchTurn),
            new SetContactPreferenceTool($this->guest),
            new SaveGuestEmailTool($this->guest),
        ]);
    }

    /**
     * Whether this turn offers the tool. A tool is left out only when the
     * guest's facts mean it could only refuse or has nothing to act on; its
     * own checks are unchanged, and every other tool is always offered.
     *
     * The cancellation request stays even with no open booking: without it,
     * asked to cancel, the Concierge filed a service request instead and told
     * the guest staff would cancel (spec 041 evaluation, 2026-12-13). With it,
     * the tool answers that there is no such booking.
     */
    private function offers(Tool $tool, ConciergeTurnState $facts): bool
    {
        return match (ToolNameResolver::resolve($tool)) {
            'GetRecommendationsTool', 'UpdateRecommendationTool' => $facts->hasOfferedRecommendations,
            'CreateBookingTool' => $this->reservation !== null,
            'SaveGuestEmailTool' => $facts->canSaveEmail,
            'CreateGuestServiceRequestTool', 'RequestRoomChangeTool' => $facts->hasActiveReservation,
            default => true,
        };
    }

    /**
     * Every write tool reaches the model wrapped, so each call is audited as
     * the Concierge acting for this guest (SPEC-083). Reads go as they are.
     */
    private function audited(Tool $tool): Tool
    {
        return $tool instanceof WritesData ? new AuditedTool($tool, AiAgentName::CONCIERGE, $this->guest) : $tool;
    }

    /**
     * The pitch tool, only on a turn that may pitch and has something to
     * offer. An ineligible turn is not merely told not to pitch: it cannot.
     *
     * @return list<Tool>
     */
    private function pitchTools(): array
    {
        $stay = $this->reservation?->stay;

        if (! $stay || ! $this->pitchTurn?->mayPitch() || ! $this->pitchTurn->offer()) {
            return [];
        }

        return [new PitchActivityTool($this->pitchTurn, $stay)];
    }
}
