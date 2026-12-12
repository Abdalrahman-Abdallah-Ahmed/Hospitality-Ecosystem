<?php

namespace App\Evals\Drivers;

use App\Ai\Agents\AdminAdvisorAgent;
use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;
use App\Models\Hotel;
use App\Models\User;
use App\Services\Ai\AdvisorTurn;
use App\Services\Ai\AdvisorTurnResult;
use App\Support\Ai\AiCostContext;
use App\Support\Ai\AiRun;
use App\Support\Audit\EventLogger;
use App\Support\Tenancy\TenantContext;
use LogicException;

/**
 * An admin's message to the advisor, through AdvisorTurn as the chat endpoint
 * and the WhatsApp advisor both send it (spec 040, research R4), so the
 * confirmation of hard-to-reverse actions is the real one: a turn whose
 * message is "yes" or "no" answers what the previous turn put to the admin.
 */
class AdvisorDriver implements AgentDriver
{
    public function __construct(
        private readonly AdvisorTurn $turn,
        private readonly HistoryWriter $history,
    ) {}

    public function agentClass(): string
    {
        return AdminAdvisorAgent::class;
    }

    public function prepareConversation(EvalCase $case, FixtureRefs $refs): ?string
    {
        $hotel = $refs->hotel($case->actor['hotel']);

        return $this->history->write($case, $this->admin($case, $refs, $hotel), AdminAdvisorAgent::class, $hotel);
    }

    public function runTurn(EvalCase $case, FixtureRefs $refs, int $turnIndex, ?string $conversationId): array
    {
        $hotel = $refs->hotel($case->actor['hotel']);
        $admin = $this->admin($case, $refs, $hotel);
        $message = $case->turns[$turnIndex]['message'];

        /** @var AdvisorTurnResult $result */
        $result = TenantContext::runForHotel($hotel->id, fn () => AiCostContext::for(
            kind: AiTriggerKind::STAFF_REQUEST,
            hotel: $hotel,
            trigger: $admin,
            agent: AiAgentName::ADMIN_ADVISOR,
            conversationId: $conversationId,
            callback: function () use ($admin, $conversationId, $message) {
                $result = EventLogger::asAiAgent(fn () => $this->turn->handle($admin, $conversationId, $message), onBehalfOf: $admin);

                // A new chat has its conversation only now, as the chat endpoint records it (SPEC-083).
                AiRun::setConversation($result->conversationId);

                return $result;
            },
        ));

        return [
            'reply' => $result->reply,
            'conversation_id' => $result->conversationId,
            'pending' => array_map(
                fn (array $item) => ['name' => $item['tool'], 'summary' => $item['summary']],
                $result->pendingConfirmation['items'] ?? [],
            ),
        ];
    }

    /**
     * The admin, working in the case's hotel: set on the in-memory relation
     * as the hotel_choice middleware does, never on the stored home hotel.
     */
    private function admin(EvalCase $case, FixtureRefs $refs, Hotel $hotel): User
    {
        $admin = $refs->get($case->actor['admin']);

        if (! $admin instanceof User) {
            throw new LogicException('The Advisor actor must be an admin.');
        }

        $admin = $admin->fresh();
        $admin->setRelation('hotel', $hotel);

        return $admin;
    }
}
