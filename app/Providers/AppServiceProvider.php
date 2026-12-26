<?php

namespace App\Providers;

use App\Contracts\Billing\PaymentGateway;
use App\Events\AdvisorToolsChosen;
use App\Events\GuardrailHit;
use App\Listeners\RecordAiUsage;
use App\Listeners\RecordTokenIp;
use App\Listeners\ReservationVoucherAutoSend;
use App\Models\AdvisorConversation;
use App\Models\Hotel;
use App\Models\HotelPolicy;
use App\Models\KnowledgeBaseArticle;
use App\Models\PitchDecision;
use App\Models\ProactiveMessage;
use App\Models\RecommendationOutcome;
use App\Models\Reservation;
use App\Models\WhatsAppDevice;
use App\Observers\HotelCreditObserver;
use App\Observers\HotelPolicyObserver;
use App\Observers\KnowledgeBaseArticleObserver;
use App\Observers\PitchDecisionObserver;
use App\Observers\ProactiveMessageObserver;
use App\Observers\RecommendationOutcomeObserver;
use App\Policies\AdvisorConversationPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\SettingsPolicy;
use App\Services\Billing\Gateway\PaymentGateways;
use App\Support\Ai\AiRun;
use App\Support\Audit\EventLogger;
use App\Support\Observability\TagsSentryScope;
use App\Support\Settings\SettingsSection;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Ai\Events\AgentFailedOver;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\GeneratingEmbeddings;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\Reranked;
use Laravel\Ai\Models\Conversation;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Resend;
use Resend\Client as ResendClient;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per process: the listener holds the start time of each
        // in-flight call between the "prompting" and "prompted" events, and a
        // fresh instance per event would have nothing to measure against.
        $this->app->singleton(RecordAiUsage::class);

        // The Resend client VoucherMailSender calls directly so it can pass an
        // idempotency key (SPEC-013, research R10). Tests bind a mock instead.
        if (! $this->app->bound(ResendClient::class)) {
            $this->app->singleton(ResendClient::class, fn () => Resend::client((string) config('services.resend.key')));
        }

        // The payment provider (spec 036). bind(), not singleton(): the manager
        // reads billing.gateway.driver on every resolve, so a test that switches
        // to the fake driver after boot gets it.
        $this->app->singleton(PaymentGateways::class, fn ($app) => new PaymentGateways($app));
        $this->app->bind(PaymentGateway::class, fn ($app) => $app->make(PaymentGateways::class)->driver());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        KnowledgeBaseArticle::observe(KnowledgeBaseArticleObserver::class);
        HotelPolicy::observe(HotelPolicyObserver::class);

        // What the Concierge offered and sent guests, in the AI activity list
        // (SPEC-083).
        PitchDecision::observe(PitchDecisionObserver::class);
        RecommendationOutcome::observe(RecommendationOutcomeObserver::class);
        ProactiveMessage::observe(ProactiveMessageObserver::class);

        // Each hotel's onboarding credit allowance (spec 035).
        Hotel::observe(HotelCreditObserver::class);

        // The conversation model is the laravel/ai package's, so policy
        // discovery cannot find ours by name (SPEC-082).
        Gate::policy(Conversation::class, ConversationPolicy::class);
        // Registered by name too: a subclass would otherwise inherit the guest
        // conversation policy above (spec 043).
        Gate::policy(AdvisorConversation::class, AdvisorConversationPolicy::class);
        // A settings section is an enum, not a model (spec 039).
        Gate::policy(SettingsSection::class, SettingsPolicy::class);

        // Lets the AI action recorder tell a write that changed something
        // from one that changed nothing (SPEC-083). A no-op unless a capture
        // is open.
        foreach (['created', 'updated', 'deleted'] as $verb) {
            Event::listen("eloquent.{$verb}: *", function (string $event, array $payload) use ($verb): void {
                EventLogger::noticeModelEvent($payload[0], $verb);
            });
        }

        // Error tags for Sentry (spec 017 FR-027). The repeated-failure
        // alert, App\Listeners\AlertOnRepeatedJobFailures, is discovered.
        TagsSentryScope::register();

        $this->refuseDebugOutsideLocal();
        $this->recordAiCost();
        $this->refusePairingCodesAsApiTokens();
        $this->throttleAuthentication();

        // Password emails open the frontend's page. This API has no web route
        // for the built-in notification to link to.
        ResetPassword::createUrlUsing(fn ($user, string $token) => config('app.frontend_url')
            .'/reset-password?token='.$token.'&email='.urlencode($user->getEmailForPasswordReset())
            // The email is written in the recipient's language, and the page opens in it (spec 053).
            .'&lang='.app()->getLocale());
    }

    /**
     * Debug mode renders stack traces with server paths into API error
     * responses. A deployed .env left with APP_DEBUG=true would publish them,
     * so it is only honoured where nobody else can reach the server.
     */
    private function refuseDebugOutsideLocal(): void
    {
        if (! $this->app->environment('local', 'testing')) {
            config(['app.debug' => false]);
        }
    }

    /**
     * The API key is shipped in the frontend bundle, so it does not stop
     * anyone reaching these routes. Login is limited per email and per IP so a
     * password can't be guessed against one account or sprayed across many.
     */
    private function throttleAuthentication(): void
    {
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        // Each request can send an email, so tighter than login. The broker
        // also sends at most one link a minute per user, whatever this allows.
        RateLimiter::for('forgot-password', fn (Request $request) => [
            Limit::perMinute(3)->by(Str::lower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perMinute(10)->by($request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        // Pairing codes are long random tokens, so this is not what stops a
        // guess; it just stops the endpoint being hammered for free.
        RateLimiter::for('pair', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Every authenticated route. Generous enough for a dashboard polling
        // several widgets, tight enough that one token cannot flood the API.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));

        // List exports (spec 021), on top of `api`: one budget per user shared
        // by all four export endpoints, so guest data cannot be pulled in bulk.
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(10)
            ->by($request->user()?->getAuthIdentifier() ?: $request->ip()));
    }

    /**
     * Attribute the cost of every AI call to the account that caused it.
     *
     * Wired here, against the AI package's own events, rather than inside the
     * agents. Centralising it is the requirement, not a preference: an agent
     * written next year is costed without anyone remembering to instrument
     * it. AgentStreamed extends AgentPrompted, so streamed responses are
     * covered by the same listener.
     */
    private function recordAiCost(): void
    {
        // The IP a session was last used from (spec 039).
        Event::listen(TokenAuthenticated::class, RecordTokenIp::class);

        // The hotel's automatic voucher email on confirmation (spec 039).
        Reservation::saved(fn (Reservation $reservation) => app(ReservationVoucherAutoSend::class)->handle($reservation));

        Event::listen(PromptingAgent::class, [RecordAiUsage::class, 'promptingAgent']);
        Event::listen(AgentPrompted::class, [RecordAiUsage::class, 'agentPrompted']);
        Event::listen(AgentFailedOver::class, [RecordAiUsage::class, 'agentFailedOver']);
        Event::listen(GeneratingEmbeddings::class, [RecordAiUsage::class, 'generatingEmbeddings']);
        Event::listen(EmbeddingsGenerated::class, [RecordAiUsage::class, 'embeddingsGenerated']);
        Event::listen(Reranked::class, [RecordAiUsage::class, 'reranked']);

        // The Advisor's tool groups (spec 041, FR-015) and the guard hits
        // (spec 042, FR-016), kept on the turn's run entry.
        Event::listen(AdvisorToolsChosen::class, fn (AdvisorToolsChosen $event) => AiRun::noteToolChoice($event->choice->toArray()));
        Event::listen(GuardrailHit::class, fn (GuardrailHit $event) => AiRun::noteGuardHit($event->toArray()));
    }

    /**
     * A WhatsApp pairing code is stored as a Sanctum token so it can be looked
     * up and expired the standard way, but it is not an API credential. It is
     * shown on a dashboard and typed into a chat; whoever saw it could
     * otherwise call the whole API as its owner.
     */
    private function refusePairingCodesAsApiTokens(): void
    {
        Sanctum::authenticateAccessTokensUsing(
            fn (PersonalAccessToken $token, bool $isValid): bool => $isValid
                && $token->name !== WhatsAppDevice::PAIRING_TOKEN_NAME,
        );
    }
}
