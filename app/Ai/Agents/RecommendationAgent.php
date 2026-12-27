<?php

namespace App\Ai\Agents;

use App\Ai\Tools\AuditedTool;
use App\Ai\Tools\CreateRecommendationTool;
use App\Ai\Tools\GetActivitiesTool;
use App\Ai\Tools\GetGuestMessagesTool;
use App\Ai\Tools\GetOwnReservationTool;
use App\Ai\Tools\KnowledgeSearchTool;
use App\Enums\AiAgentName;
use App\Enums\RecommendationSource;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Support\Localization\Locale;
use Laravel\Ai\Attributes\MaxSteps;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Attributes\UseCheapestModel;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Conversational;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Limits: reads, then up to 3 creates; 6 steps of 15 s fit the 90 s worker timeout.
 */
#[UseCheapestModel]
#[MaxSteps(6)]
#[Timeout(15)]
class RecommendationAgent implements Agent, Conversational, HasTools
{
    use Promptable;

    public function __construct(
        public Hotel $hotel,
        public Reservation $reservation,
        // Where the generation came from, recorded on every recommendation
        // so the approval queue can show it.
        public RecommendationSource $source = RecommendationSource::STAFF_REQUEST,
    ) {}

    /**
     * Get the list of messages comprising the conversation so far.
     */
    public function messages(): iterable
    {
        return [];
    }

    /**
     * Get the instructions that the agent should follow.
     */
    public function instructions(): Stringable|string
    {
        // The whole team reads the reason, so it follows the hotel, not the guest or the reader (spec 053, R6).
        $language = Locale::englishName(Locale::forHotel($this->hotel));

        return <<<PROMPT
            You are an activity-recommendation engine for {$this->hotel->name}. You've been asked to generate
            recommendations for one specific guest reservation.

            You have tools available to ground your recommendations in real, current data:
            - A tool to fetch this hotel's activities, including category, description, and price.
            - A knowledge-base search tool covering this hotel's own articles/policies and the shared global
              knowledge base. Use it before recommending: check for any eligibility rules (e.g. age/health
              restrictions) or other policy relevant to the activities you're considering, and let anything
              you find override your own judgment. When a result whose scope is "hotel" and one whose scope is
              "general" disagree, follow the "hotel" result: it is this hotel's own rule.
            - A tool to fetch the guest's own reservation, including party composition (adults/children), room
              tier, and reservation value.
            - A tool to fetch this hotel's recent guest messages — check for anything from this guest that
              signals a preference, complaint, or interest.
            - A tool to record a recommendation once you've decided on it.

            Recommend up to 3 activities that best fit this guest's party composition, room tier, reservation
            value, and anything relevant in their messages. For each one, call the create-recommendation tool
            with the activity, a short reason grounded in the guest's actual data, and your predicted
            confidence. Only recommend activities the activities tool actually returned — never invent one. If
            nothing fits well, it's fine to recommend fewer than 3, including none.
            Write every reason in {$language}, the hotel's default language, whatever language the data or the guest's
            messages are in. Names of people, rooms and activities stay as the data has them, and ids are codes: give
            them exactly as the tools returned them.
            Summarize themes; never quote a guest's message word for word, in a reason or anywhere else.
            PROMPT;
    }

    /**
     * Get the tools available to the agent.
     *
     * @return Tool[]
     */
    public function tools(): iterable
    {
        return [
            new GetActivitiesTool($this->hotel),
            new KnowledgeSearchTool($this->hotel),
            new GetOwnReservationTool($this->reservation),
            new GetGuestMessagesTool($this->hotel, $this->reservation->guest),
            // Audited once per recommendation (SPEC-083). The agent holds no
            // user, so nobody is named as the one it acted for.
            new AuditedTool(new CreateRecommendationTool($this->hotel, $this->reservation, $this->source), AiAgentName::RECOMMENDATION),
        ];
    }
}
