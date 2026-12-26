<?php

namespace App\Jobs;

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\ActorKind;
use App\Enums\AiAgentName;
use App\Enums\AiTriggerKind;
use App\Enums\InboundMessageStatus;
use App\Enums\MeterFeature;
use App\Enums\QueueLane;
use App\Enums\SenderType;
use App\Exceptions\AiRefusedException;
use App\Exceptions\CreditsExhaustedException;
use App\Exceptions\FeatureNotInPlanException;
use App\Exceptions\HotelCreditLimitReachedException;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\User;
use App\Models\WhatsAppInboundMessage;
use App\Services\Ai\AdvisorTurn;
use App\Services\Billing\HotelCreditBudget;
use App\Services\Bookings\BookingUpdates;
use App\Services\Concierge\DailyAiMessageCap;
use App\Services\GuestContactPreferenceService;
use App\Services\GuestContactService;
use App\Services\GuestRequestService;
use App\Services\Metering\MeteringService;
use App\Services\Pitching\PitchCoordinator;
use App\Services\WhatsAppMessageService;
use App\Support\Ai\AiCostContext;
use App\Support\Ai\AiRun;
use App\Support\Audit\EventLogger;
use App\Support\Localization\Locale;
use App\Support\Pitching\PitchTurn;
use App\Support\Settings\HotelSettings;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Models\Conversation;
use RuntimeException;
use Throwable;

/**
 * Generates and sends the AI reply for an inbound WhatsApp message. Sender
 * recognition and the device-pairing check already happened synchronously
 * in WhatsAppController::whatsappWebhook() before this job was dispatched —
 * this job only does the slow part (the LLM call and the outbound send),
 * which is why it's queued rather than run inline in the webhook request.
 *
 * Generating and sending are separate steps with different retry rules:
 *
 * - The reply is generated at most once per message. The agent's tools
 *   write real records (bookings, tasks, reservations), so running the turn
 *   again after a failure could book the guest twice. A turn that fails, or
 *   that an earlier attempt started and never finished, gets an apology
 *   instead.
 * - The generated reply is stored on the inbound message before it is sent,
 *   so a failed send is retried on its own, with backoff, without asking
 *   the model again.
 */
class ProcessInboundWhatsAppMessageJob implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const NOT_PAIRED_REPLY = 'This number is not yet paired to your account. Please pair your WhatsApp device from the dashboard before using the advisor here.';

    public const FAILED_REPLY = "Sorry, something went wrong on our side and I couldn't answer that. Please try again in a moment, or contact the hotel directly.";

    private const SUSPENDED_REPLY_SECONDS = 86400;

    /**
     * An agent turn with several tool calls can run well past a minute. Must
     * stay below the queue connection's retry_after, or the queue hands the
     * same job to a second worker while the first is still running it.
     */
    public int $timeout = 300;

    /** Failed sends retried before giving up. */
    public int $maxExceptions = 3;

    /**
     * Set when this run's reply is the hotel's holding message (spec 039):
     * the Cache key to remember after the send, and until when.
     *
     * @var array{0: string, 1: CarbonInterface}|null
     */
    private ?array $holdingReply = null;

    /** Set when this run's reply is the Concierge's own, not a fixed text. */
    private bool $answered = false;

    public function __construct(
        public WhatsAppInboundMessage $inbound,
        public string $phoneNumber,
        public string $messageText,
        public SenderType $senderType,
        public User|Guest|null $sender,
        public ?Hotel $hotel,
        public ?Reservation $reservation,
        public bool $devicePaired,
        public ?string $imageMediaId = null,
        // Meta's own message timestamp (Unix seconds), so a queue delay does
        // not shift the recorded contact time.
        public ?int $receivedAt = null,
    ) {
        // A guest is waiting on the other end (spec 017 FR-020).
        $this->onQueue(QueueLane::REALTIME->value);
    }

    /**
     * One message per sender at a time: two quick messages must not race on
     * the same remembered conversation. The second waits and retries rather
     * than running alongside the first.
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('whatsapp-sender:'.$this->phoneNumber))
                ->releaseAfter(5)
                ->expireAfter($this->timeout + 30),
        ];
    }

    /**
     * Waiting behind the sender's previous message counts as a release, not
     * a failure, so the job is bounded by time rather than by attempts.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    public function handle(WhatsAppMessageService $whatsApp, MeteringService $metering): void
    {
        $inbound = $this->inbound->fresh();

        if (! $inbound || $inbound->replied_at) {
            return;
        }

        // Unknown numbers are ignored in the webhook (SPEC-007 Q3); one that
        // still arrives here gets no reply either.
        if ($this->senderType === SenderType::UNKNOWN) {
            $inbound->update(['status' => InboundMessageStatus::IGNORED]);

            return;
        }

        $this->recordContact();

        if ($inbound->reply_text === null) {
            $reply = $this->replyFor($inbound, $whatsApp, $metering);

            if (! $this->answered) {
                $this->tellLostConfirmations($inbound);
            }

            // A suspended hotel's sender, or a guest of an account with no
            // credits, was told in the last 24 hours. The message stays
            // stored, with no reply.
            if ($reply === null) {
                $inbound->update(['status' => InboundMessageStatus::THROTTLED]);

                return;
            }

            $inbound->update(['reply_text' => $reply]);
        }

        $whatsApp->send($this->phoneNumber, $inbound->reply_text);

        $this->rememberSuspendedReply($inbound->reply_text);
        $this->rememberCreditsReply($inbound->reply_text);
        $this->rememberHoldingReply();

        $inbound->update(['status' => InboundMessageStatus::REPLIED, 'replied_at' => now()]);

        // A pitch the turn staged reached the guest only now. Read from the
        // rows, so a send that succeeds on a retry still counts it.
        if ($this->sender instanceof Guest && $inbound->generation_started_at) {
            app(PitchCoordinator::class)->delivered($this->sender, $inbound->generation_started_at, $inbound->reply_text);
        }
    }

    /**
     * The guest contacted us whether or not we manage to answer, so this runs
     * before the agent — whose call can throw, for example at the daily spend
     * ceiling. Idempotent, so a retried job stamps nothing new. Failing here
     * must never stop the reply.
     */
    private function recordContact(): void
    {
        if ($this->senderType !== SenderType::GUEST || ! $this->sender instanceof Guest) {
            return;
        }

        try {
            app(GuestContactService::class)->recordInbound(
                $this->sender,
                $this->reservation?->stay,
                $this->receivedAt ? Carbon::createFromTimestamp($this->receivedAt) : now(),
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * The guest will not read the reply this turn should have given them. A
     * booking it confirmed at once is then told by a booking update instead
     * (spec 048, FR-009). Repeating this sends nothing more, and failing here
     * must never stop the reply.
     */
    private function tellLostConfirmations(WhatsAppInboundMessage $inbound): void
    {
        if ($this->sender instanceof Guest && $inbound->generation_started_at) {
            rescue(fn () => app(BookingUpdates::class)->replyLost(
                $this->sender,
                $inbound->generation_started_at,
                // Later messages run while this one waits to retry its send.
                until: WhatsAppInboundMessage::query()
                    ->where('phone_number', $inbound->phone_number)
                    ->where('generation_started_at', '>', $inbound->generation_started_at)
                    ->oldest('generation_started_at')
                    ->first()?->generation_started_at,
            ));
        }
    }

    public function failed(?Throwable $exception): void
    {
        $inbound = $this->inbound->fresh();
        $inbound?->update(['status' => InboundMessageStatus::FAILED]);

        // The reply never went out, so a pitch it staged never reached the
        // guest and must not count toward their caps.
        if ($this->sender instanceof Guest && $inbound?->generation_started_at) {
            app(PitchCoordinator::class)->abandon($this->sender, $inbound->generation_started_at);
        }

        if ($inbound && ! $inbound->replied_at) {
            $this->tellLostConfirmations($inbound);
        }
    }

    /**
     * The fixed confirmation when a guest's whole message is an opt-out or
     * opt-in keyword, after applying it. Null for any other message.
     */
    private function contactPreferenceReply(): ?string
    {
        if ($this->senderType !== SenderType::GUEST || ! $this->sender instanceof Guest) {
            return null;
        }

        $preferences = app(GuestContactPreferenceService::class);
        $keyword = $preferences->matchKeyword($this->messageText);

        if ($keyword === null) {
            return null;
        }

        TenantContext::runForHotel($this->sender->hotel_id, fn () => $keyword === 'opt_out'
            ? $preferences->optOut($this->sender, GuestContactPreferenceService::SOURCE_GUEST)
            : $preferences->optIn($this->sender, GuestContactPreferenceService::SOURCE_GUEST));

        $locale = Locale::forGuest($this->sender);

        return __($keyword === 'opt_out' ? 'proactive.opt_out.confirmed' : 'proactive.opt_out.resumed', [], $locale);
    }

    /**
     * The id a suspended sender's fixed reply is limited by: their hotel's, or
     * their account's when they have no hotel left. Null when not suspended.
     */
    private function suspendedSubjectId(): ?string
    {
        $hotel = $this->hotel ?? ($this->sender?->hotel_id ? Hotel::withTrashed()->find($this->sender->hotel_id) : null);

        if ($hotel) {
            return $hotel->isSuspended() ? $hotel->id : null;
        }

        $account = $this->sender instanceof User ? $this->sender->account(withTrashed: true) : null;

        return $account?->isSuspended() ? $account->id : null;
    }

    /**
     * A suspended hotel's fixed reply, at most once per 24 hours per hotel and
     * phone number: null after that. The limit is only marked once the reply
     * has gone out, so a crash or a failed send doesn't leave the sender
     * untold. WithoutOverlapping runs one message per sender at a time, so two
     * can't both pass this check.
     */
    private function suspendedReply(string $subjectId): ?string
    {
        if (Cache::has($this->suspendedReplyKey($subjectId))) {
            return null;
        }

        return $this->unavailableReply();
    }

    private function rememberSuspendedReply(string $reply): void
    {
        // The text is checked first, so a normal reply costs no query here.
        if (! in_array($reply, [__('suspension.guest_reply', [], 'en'), __('suspension.guest_reply', [], 'ar')], true)) {
            return;
        }

        if ($subjectId = $this->suspendedSubjectId()) {
            Cache::put($this->suspendedReplyKey($subjectId), 1, self::SUSPENDED_REPLY_SECONDS);
        }
    }

    private function suspendedReplyKey(string $subjectId): string
    {
        return 'suspended-reply:'.$subjectId.':'.$this->phoneNumber;
    }

    /**
     * The account has no AI credits (spec 035, FR-019). A guest is never left
     * silent: every message is escalated to staff (one open escalation per
     * guest, later messages added to it), and the guest gets a fixed reply at
     * most once per 24 hours, with no AI call. Staff on the WhatsApp advisor
     * are told why it stopped.
     */
    private function creditsExhaustedReply(): ?string
    {
        if (! $this->sender instanceof Guest) {
            return __('billing.credits_exhausted', [], Locale::forRecipient($this->sender));
        }

        if ($this->hotel) {
            app(GuestRequestService::class)->escalate(
                $this->sender,
                $this->hotel,
                $this->reservation,
                __('system_tasks.no_credits', ['message' => $this->messageText], Locale::forHotel($this->hotel)),
            );
        }

        if (Cache::has($this->creditsReplyKey())) {
            return null;
        }

        return __('billing.credits_exhausted_guest_reply', [], Locale::forGuest($this->sender));
    }

    /**
     * The hotel stopped its AI for now (spec 039): the daily message cap or its
     * credit limit. Like the credits path above, the guest is never left
     * silent: they are escalated to staff, and get the hotel's holding message
     * once per conversation until the AI opens again, with no AI call.
     */
    private function holdingReply(string $prefix, CarbonInterface $until, string $reasonKey): ?string
    {
        if (! $this->sender instanceof Guest || ! $this->hotel) {
            return $this->unavailableReply();
        }

        app(GuestRequestService::class)->escalate(
            $this->sender,
            $this->hotel,
            $this->reservation,
            __("system_tasks.{$reasonKey}", ['message' => $this->messageText], Locale::forHotel($this->hotel)),
        );

        $key = "{$prefix}-reply:{$this->hotel->id}:{$this->phoneNumber}:{$until->getTimestamp()}";

        if (Cache::has($key)) {
            return null;
        }

        $this->holdingReply = [$key, $until];
        $locale = Locale::forGuest($this->sender);

        return HotelSettings::for($this->hotel)->get('ai_concierge.cap_holding_message')
            ?: __('concierge.cap_holding_reply', [], $locale);
    }

    /** The AI cannot answer now, in the sender's language: the same text a suspended hotel sends. */
    private function unavailableReply(): string
    {
        return __('suspension.guest_reply', [], Locale::forRecipient($this->sender));
    }

    /** When the account's next billing period starts: a month after this one. */
    private function nextPeriodStart(): CarbonInterface
    {
        return app(HotelCreditBudget::class)->periodStart($this->hotel)->copy()->addMonthNoOverflow();
    }

    private function rememberHoldingReply(): void
    {
        if ($this->holdingReply) {
            [$key, $until] = $this->holdingReply;
            Cache::put($key, 1, $until);
        }
    }

    private function rememberCreditsReply(string $reply): void
    {
        if (in_array($reply, [__('billing.credits_exhausted_guest_reply', [], 'en'), __('billing.credits_exhausted_guest_reply', [], 'ar')], true)) {
            Cache::put($this->creditsReplyKey(), 1, (int) config('billing.credits_guest_reply_seconds'));
        }
    }

    private function creditsReplyKey(): string
    {
        return 'credits-reply:'.($this->hotel?->id ?? 'none').':'.$this->phoneNumber;
    }

    private function replyFor(WhatsAppInboundMessage $inbound, WhatsAppMessageService $whatsApp, MeteringService $metering): ?string
    {
        if ($this->senderType === SenderType::ADMIN && ! $this->devicePaired) {
            return self::NOT_PAIRED_REPLY;
        }

        // "STOP" and its equivalents are handled in code, without the AI: a
        // guest asking for no more messages must not depend on a model
        // understanding them, nor pay for a turn (SPEC-073 FR-035).
        if ($keywordReply = $this->contactPreferenceReply()) {
            return $keywordReply;
        }

        // An earlier attempt started the turn and died before storing a
        // reply (worker killed, timeout). Its tool calls may already have
        // written records, so running it again is not safe.
        if ($inbound->generation_started_at) {
            return self::FAILED_REPLY;
        }

        // No AI runs for a suspended hotel. The WhatsApp advisor can't choose a
        // hotel, so an admin follows their default hotel and doesn't move to
        // another one (spec 024).
        if ($subjectId = $this->suspendedSubjectId()) {
            return $this->suspendedReply($subjectId);
        }

        // The hotel's daily AI message cap is reached (spec 039, FR-019): no AI
        // call and no credits; the guest is handed to staff.
        $cap = app(DailyAiMessageCap::class);

        if ($this->sender instanceof Guest && $this->hotel && $cap->reached($this->hotel)) {
            return $this->holdingReply('ai-cap', $cap->resetsAt($this->hotel), 'daily_cap');
        }

        $inbound->update(['generation_started_at' => now()]);

        try {
            [$reply, $pitchTurn] = $this->generate($whatsApp);
        } catch (CreditsExhaustedException) {
            return $this->creditsExhaustedReply();
        } catch (HotelCreditLimitReachedException) {
            // Opens again when the period changes or the owner raises the limit.
            return $this->holdingReply('hotel-credit-limit', $this->nextPeriodStart(), 'credit_limit');
        } catch (FeatureNotInPlanException) {
            // An admin asking the advisor on a plan without it (spec 044): say why.
            return $this->sender instanceof Guest
                ? $this->unavailableReply()
                : __('billing.not_in_plan_whatsapp_reply', [], Locale::forRecipient($this->sender));
        } catch (AiRefusedException) {
            return $this->unavailableReply();
        } catch (Throwable $e) {
            report($e);

            return self::FAILED_REPLY;
        }

        // Metered once, when the model actually answered — generation never
        // repeats for a message, so neither does this. Through safely(), so
        // nothing about counting the message can stop the guest receiving it.
        // This is also the externally-triggered cost path: anyone who can
        // message the hotel's number can cause spend here.
        if ($this->hotel) {
            $metering->safely(fn (MeteringService $m) => $m->recordForHotel(
                hotel: $this->hotel,
                feature: MeterFeature::AI_MESSAGES,
                source: $this->sender,
                idempotencyKey: 'whatsapp-inbound:'.$inbound->id,
                metadata: ['channel' => 'whatsapp', 'sender_type' => $this->senderType->value],
                actorKind: ActorKind::AI_AGENT,
            ));

            // A counted reply: tell the admins when the cap is near or reached.
            if ($this->sender instanceof Guest) {
                $metering->safely(fn () => $cap->afterSend($this->hotel));
            }
        }

        if ($pitchTurn) {
            app(PitchCoordinator::class)->complete($pitchTurn);
        }

        return $reply;
    }

    /**
     * @return array{0: string, 1: ?PitchTurn} the reply, and the guest turn's pitching state
     */
    private function generate(WhatsAppMessageService $whatsApp): array
    {
        // Only the admin advisor knows what to do with a reservation
        // screenshot (it has the create-reservation tool); a guest sending
        // a photo just falls through to its caption text, if any.
        $attachments = [];
        $messageText = $this->messageText;

        if ($this->imageMediaId && $this->senderType === SenderType::ADMIN) {
            $media = $whatsApp->downloadMedia($this->imageMediaId);
            $attachments[] = Image::fromBase64(base64_encode($media['content']), $media['mime_type']);

            if ($messageText === '') {
                $messageText = 'Extract the reservation details from this screenshot and create the reservation.';
            }
        }

        // Queue workers have no HTTP request, so the tenant scope would
        // otherwise be unrestricted here. Every tool already filters by
        // hotel itself; scoping the whole turn means a tool that forgets to
        // still cannot reach another hotel's records.
        //
        // The concierge/advisor agents write records through their tools
        // (reservations, service-request tasks, recommendation updates) — all
        // of it belongs to the AI actor, not a human.
        //
        // Wrapped in a cost context as well: declaring the trigger here is
        // what lets the cost report separate guest-driven spend — which
        // nothing we decide bounds — from our own scheduled work. The context
        // also enforces the daily ceilings for this account.
        //
        // A guest turn decides whether it may pitch before the concierge
        // runs, inside the same cost context: the turn classifier is an AI
        // call caused by this guest message.
        if ($this->senderType === SenderType::ADMIN) {
            return [$this->adviseAdmin($messageText, $attachments), null];
        }

        $agent = GuestConciergeAgent::make(guest: $this->sender, hotel: $this->hotel, reservation: $this->reservation);
        $agent->continueLastConversation($this->sender);

        $response = TenantContext::runForHotel($this->hotel?->id, fn () => AiCostContext::for(
            kind: $this->senderType === SenderType::GUEST
                ? AiTriggerKind::GUEST_MESSAGE
                : AiTriggerKind::STAFF_REQUEST,
            hotel: $this->hotel,
            trigger: $this->sender,
            agent: AiAgentName::CONCIERGE,
            conversationId: $agent->currentConversation(),
            // Tool writes are recorded by AuditedTool. This wrapper attributes
            // the rest of the turn — the pitch bookkeeping written outside any
            // tool — to the Concierge acting for this sender (SPEC-083).
            callback: fn () => EventLogger::asAiAgent(function () use ($agent, $messageText, $attachments) {
                if ($agent instanceof GuestConciergeAgent) {
                    $agent->pitchTurn = app(PitchCoordinator::class)->begin(
                        $this->sender,
                        $this->hotel,
                        $this->reservation,
                        $messageText,
                        $agent->currentConversation(),
                    );
                }

                $response = $agent->prompt($messageText, attachments: $attachments);

                // A first message starts its conversation only now.
                AiRun::setConversation($agent->currentConversation());

                return $response;
            }, onBehalfOf: $this->sender, ai: array_filter([
                'agent' => AiAgentName::CONCIERGE->value,
                'conversation_id' => $agent->currentConversation(),
            ])),
        ));

        // A turn that ran out of steps can end with no text at all. The guest
        // must never get a blank message: it is a failed turn (spec 040).
        if (trim((string) $response->text) === '') {
            throw new RuntimeException('The concierge returned an empty reply.');
        }

        $this->answered = ! ($agent instanceof GuestConciergeAgent && $agent->replyReplaced);

        return [$response->text, $agent instanceof GuestConciergeAgent ? $agent->pitchTurn : null];
    }

    /**
     * An admin's message goes through the same advisor turn as the chat
     * endpoint (AdvisorTurn), so a hard-to-reverse action waits for their
     * "yes" here too: the reply lists what will happen and asks them to
     * answer YES or NO. Their writes are audited as the AI acting for them,
     * although no one is signed in to a queue job.
     *
     * @param  array<int, mixed>  $attachments
     */
    private function adviseAdmin(string $messageText, array $attachments): string
    {
        $turn = app(AdvisorTurn::class);
        $conversationId = $turn->whatsAppConversation($this->sender);

        $result = TenantContext::runForHotel($this->hotel?->id, fn () => AiCostContext::for(
            kind: AiTriggerKind::STAFF_REQUEST,
            hotel: $this->hotel,
            trigger: $this->sender,
            agent: AiAgentName::ADMIN_ADVISOR,
            conversationId: $conversationId,
            callback: fn () => EventLogger::asAiAgent(
                fn () => $turn->handle($this->sender, $conversationId, $messageText, attachments: $attachments),
                onBehalfOf: $this->sender,
            ),
        ));

        return $result->reply;
    }
}
