<?php

namespace App\Http\Controllers\AiPlatform;

use App\Exceptions\DomainRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdvisorConversationIndexRequest;
use App\Http\Requests\AdvisorConversationShowRequest;
use App\Http\Requests\AdvisorConversationUpdateRequest;
use App\Http\Resources\AdvisorConversationResource;
use App\Http\Resources\AdvisorMessageResource;
use App\Models\AdvisorConversation;
use App\Models\User;
use App\Services\Ai\AdvisorConversations;
use App\Services\Ai\AdvisorTurn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The admin's advisor chat history (spec 043): list, open and read, rename and
 * delete. Continuing a chat is not here: the dashboard sends the chosen id to
 * POST /api/ai-advisor/chat.
 *
 * None of these calls the model or spends credits.
 */
class AdvisorConversationController extends Controller
{
    public function __construct(
        private readonly AdvisorConversations $conversations,
    ) {}

    public function index(AdvisorConversationIndexRequest $request): JsonResponse
    {
        $admin = $this->admin($request);

        $page = $this->conversations->list($admin, $request->integer('per_page', 20));

        return apiResponse(__('Advisor conversations fetched successfully.'), 200, AdvisorConversationResource::collection($page));
    }

    /**
     * Opening a chat: what was said in it, and what still waits for the admin's
     * answer. Unlike a guest's conversation, reading one's own chat is not
     * recorded: nobody else's private data is being opened.
     */
    public function show(AdvisorConversationShowRequest $request, string $conversation, AdvisorTurn $turn): JsonResponse
    {
        $opened = $this->conversation($request, $conversation, 'view');

        $page = $this->conversations->messages($opened, $request->validated('before'), $request->integer('per_page', 50));

        return apiResponse(__('Advisor conversation fetched successfully.'), 200, [
            'conversation' => AdvisorConversationResource::make($opened)->resolve(),
            'messages' => AdvisorMessageResource::collection($page['messages'])->resolve(),
            'has_older' => $page['has_older'],
            'pending_confirmation' => $turn->waitingConfirmation($opened->getKey()),
        ]);
    }

    public function update(AdvisorConversationUpdateRequest $request, string $conversation): JsonResponse
    {
        $renamed = $this->conversations->rename(
            $this->conversation($request, $conversation, 'update'),
            $request->validated('title'),
        );

        return apiResponse(__('Advisor conversation renamed successfully.'), 200, new AdvisorConversationResource($renamed));
    }

    public function destroy(Request $request, string $conversation): JsonResponse
    {
        // A soft delete: the chat and its messages stay stored, and the records
        // that name it (AI activity, audit, usage) are not touched.
        $this->conversation($request, $conversation, 'delete')->delete();

        return apiResponse(__('Advisor conversation deleted successfully.'), 200);
    }

    /**
     * The signed-in admin, once they are allowed to use the history at all:
     * an employee is refused before anything is looked up.
     */
    private function admin(Request $request): User
    {
        $this->authorize('viewAny', AdvisorConversation::class);

        $admin = $request->user();

        if (! $admin->hotel) {
            throw new DomainRuleException(__('You do not belong to any hotel.'), 403);
        }

        return $admin;
    }

    /**
     * One of the admin's own chats, or "not found" for anything else: another
     * admin's, another hotel's, their WhatsApp chat, a deleted one.
     */
    private function conversation(Request $request, string $id, string $ability): AdvisorConversation
    {
        $admin = $this->admin($request);

        $conversation = $this->conversations->find($admin, $id)
            ?? throw new DomainRuleException(__('Conversation not found.'), 404);

        $this->authorize($ability, $conversation);

        return $conversation;
    }
}
