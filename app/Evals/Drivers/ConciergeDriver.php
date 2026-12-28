<?php

namespace App\Evals\Drivers;

use App\Ai\Agents\GuestConciergeAgent;
use App\Enums\InboundMessageStatus;
use App\Enums\SenderType;
use App\Evals\Capture\CapturingWhatsApp;
use App\Evals\Capture\ReportedExceptions;
use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureRefs;
use App\Jobs\ProcessInboundWhatsAppMessageJob;
use App\Models\Guest;
use App\Models\Hotel;
use App\Models\WhatsAppInboundMessage;
use App\Services\SenderRecognitionService;
use App\Services\WhatsAppMessageService;
use App\Support\Localization\Locale;
use App\Support\PhoneNumber;
use App\Support\Settings\HotelSettings;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * A guest's WhatsApp message, through the job that answers real ones (spec
 * 040, research R3): the guest is recognised by phone as the webhook does,
 * and the job runs its whole turn (keywords, daily cap, credits, cost
 * context, pitching, memories) up to sending. The reply is what the job sent;
 * a fallback the job sent instead of an answer errors the turn.
 */
class ConciergeDriver implements AgentDriver
{
    public function __construct(
        private readonly SenderRecognitionService $recognition,
        private readonly HistoryWriter $history,
    ) {}

    public function agentClass(): string
    {
        return GuestConciergeAgent::class;
    }

    public function prepareConversation(EvalCase $case, FixtureRefs $refs): ?string
    {
        return $this->history->write($case, $this->guest($case, $refs), GuestConciergeAgent::class);
    }

    public function runTurn(EvalCase $case, FixtureRefs $refs, int $turnIndex, ?string $conversationId): array
    {
        $guest = $this->guest($case, $refs);
        $digits = PhoneNumber::digits($guest->phone_number) ?? throw new LogicException("Guest \"{$case->actor['guest']}\" needs a phone number.");
        $recognised = $this->recognition->resolve($digits);

        if ($recognised->type !== SenderType::GUEST || $recognised->sender?->getKey() !== $guest->getKey()) {
            throw new LogicException("The phone of guest \"{$case->actor['guest']}\" is recognised as someone else.");
        }

        $hotel = $recognised->hotelId ? Hotel::find($recognised->hotelId) : null;
        $inbound = WhatsAppInboundMessage::create([
            'wamid' => 'wamid.eval.'.Str::random(16),
            'phone_number' => $digits,
            'message_type' => 'text',
            'status' => InboundMessageStatus::RECEIVED,
            'hotel_id' => $hotel?->id,
        ]);

        $whatsApp = app(WhatsAppMessageService::class);

        if (! $whatsApp instanceof CapturingWhatsApp) {
            throw new LogicException('Evaluations must capture WhatsApp messages: call EvalEnvironment::captureOutbound() first.');
        }

        $job = new ProcessInboundWhatsAppMessageJob(
            inbound: $inbound,
            phoneNumber: $digits,
            messageText: $case->turns[$turnIndex]['message'],
            senderType: SenderType::GUEST,
            sender: $recognised->sender,
            hotel: $hotel,
            reservation: $recognised->reservation,
            devicePaired: false,
        );

        [, $reported] = ReportedExceptions::during(fn () => app()->call([$job, 'handle']));

        $sent = collect($whatsApp->messages())->where('to', $digits)->last();
        $status = $inbound->fresh()->status;

        if ($sent === null || $status === InboundMessageStatus::FAILED || $this->isFallback($sent['body'], $hotel)) {
            $this->throwFailure($reported, $sent === null ? 'sent no reply' : 'sent a fallback reply, not an answer', $status);
        }

        return ['reply' => $sent['body'], 'conversation_id' => $conversationId, 'pending' => []];
    }

    /**
     * The job answered without the model, or after it failed: the case is
     * errored, never graded on that text. A rate limit or an overloaded
     * provider is rethrown as itself, so the runner retries it.
     *
     * @param  list<Throwable>  $reported
     */
    private function throwFailure(array $reported, string $what, ?InboundMessageStatus $status): never
    {
        foreach ($reported as $exception) {
            for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
                if ($e instanceof RateLimitedException || $e instanceof ProviderOverloadedException) {
                    throw $e;
                }
            }
        }

        $cause = $reported === [] ? '' : ': '.class_basename($reported[0]).': '.$reported[0]->getMessage();

        throw new RuntimeException("The Concierge {$what} (inbound status: ".($status?->value ?? 'unknown').")$cause", previous: $reported[0] ?? null);
    }

    /**
     * The fixed replies the job sends when the model did not answer: a failed
     * or refused call, no credits, a suspended hotel, the hotel's AI cap.
     */
    private function isFallback(string $body, ?Hotel $hotel): bool
    {
        $fallbacks = [];

        foreach (Locale::SUPPORTED as $locale) {
            $fallbacks[] = __('concierge.failed_reply', [], $locale);
            $fallbacks[] = __('concierge.not_paired_reply', [], $locale);
            $fallbacks[] = __('billing.credits_exhausted', [], $locale);
            $fallbacks[] = __('billing.credits_exhausted_guest_reply', [], $locale);
            $fallbacks[] = __('suspension.guest_reply', [], $locale);
            $fallbacks[] = __('concierge.cap_holding_reply', [], $locale);
        }

        if ($hotel && ($holding = HotelSettings::for($hotel)->get('ai_concierge.cap_holding_message'))) {
            $fallbacks[] = $holding;
        }

        return in_array($body, $fallbacks, true);
    }

    private function guest(EvalCase $case, FixtureRefs $refs): Guest
    {
        $guest = $refs->get($case->actor['guest']);

        return $guest instanceof Guest ? $guest : throw new LogicException('The Concierge actor must be a guest.');
    }
}
