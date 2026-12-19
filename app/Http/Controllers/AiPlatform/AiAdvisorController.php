<?php

namespace App\Http\Controllers\AiPlatform;

use App\Enums\ActorKind;
use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Enums\MeterFeature;
use App\Exceptions\AiRefusedException;
use App\Exceptions\CreditsExhaustedException;
use App\Exceptions\FeatureNotInPlanException;
use App\Exceptions\PendingConfirmationChangedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiAdvisorChatRequest;
use App\Services\Ai\AdvisorConversations;
use App\Services\Ai\AdvisorTurn;
use App\Services\Metering\MeteringService;
use App\Support\Ai\AiCostContext;
use App\Support\Ai\AiRun;
use Laravel\Ai\Exceptions\ApprovalMismatchException;

class AiAdvisorController extends Controller
{
    /**
     * Send a message to the admin advisor and get a reply — or answer the
     * actions it is waiting to have confirmed (contracts/advisor-chat-api.md).
     */
    public function chat(AiAdvisorChatRequest $request, MeteringService $metering, AdvisorTurn $turn, AdvisorConversations $conversations)
    {
        $user = $request->user();

        if (! $user->isAdmin()) {
            return apiResponse('This action is unauthorized.', 403);
        }

        if (! $user->hotel) {
            return apiResponse('You do not belong to any hotel.', 403);
        }

        $conversationId = $request->validated('conversation_id');

        // Only the admin's own dashboard chats in this hotel, not deleted: the
        // same lookup as the history (spec 043). Their WhatsApp conversation is
        // not one, so a "yes" there can never come from this screen.
        if ($conversationId && $conversations->find($user, $conversationId) === null) {
            return apiResponse('Conversation not found.', 404);
        }

        // A logged-in human asked for this, so its cost is bounded by staff
        // behaviour rather than by whoever has the hotel's number.
        try {
            $result = AiCostContext::for(
                kind: AiTriggerKind::STAFF_REQUEST,
                hotel: $user->hotel,
                trigger: $user,
                agent: AiAgentName::ADMIN_ADVISOR,
                conversationId: $conversationId,
                callback: function () use ($turn, $user, $conversationId, $request) {
                    $result = $turn->handle(
                        $user,
                        $conversationId,
                        $request->validated('message'),
                        $request->validated('decision'),
                        $request->validated('pending_ids'),
                    );

                    // A new chat has its conversation only now (SPEC-083).
                    AiRun::setConversation($result->conversationId);

                    return $result;
                },
            );
        } catch (PendingConfirmationChangedException $e) {
            return apiResponse($e->getMessage(), 409, ['pending_confirmation' => $e->pendingConfirmation]);
        } catch (ApprovalMismatchException) {
            return apiResponse('The actions waiting for confirmation have changed. Review them again.', 409, [
                'pending_confirmation' => null,
            ]);
        } catch (FeatureNotInPlanException $e) {
            // Not in the plan (spec 044): the client shows an upgrade prompt.
            return $e->render();
        } catch (CreditsExhaustedException $e) {
            // Out of credits says so, so the owner can buy more (spec 035).
            // 402 is shared with a read-only account; clients read body.reason.
            return apiResponse($e->publicMessage(), 402, ['reason' => $e->reason()]);
        } catch (AiRefusedException) {
            // The exception's own message names the account's spend and
            // ceiling — cost of goods. The admin is told only that the
            // assistant is unavailable, as a guest is on WhatsApp.
            return apiResponse('The AI assistant is temporarily unavailable. Try again later.', 503);
        }

        $metering->safely(fn (MeteringService $m) => $m->recordForHotel(
            hotel: $user->hotel,
            feature: MeterFeature::AI_MESSAGES,
            source: $user,
            metadata: ['channel' => 'advisor_chat'],
            actorKind: ActorKind::AI_AGENT,
        ));

        return apiResponse('Advisor replied successfully.', 200, [
            'conversation_id' => $result->conversationId,
            'reply' => $result->reply,
            'pending_confirmation' => $result->pendingConfirmation,
        ]);
    }
}
