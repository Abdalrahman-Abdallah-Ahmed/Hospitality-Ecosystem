<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Agents\GuestConciergeAgent;
use App\Ai\Guardrails\GuardedAgent;
use App\Ai\Guardrails\GuardrailMiddleware;
use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\Concierge\ConciergePrompt;
use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\PromptAssembler;
use App\Ai\Prompts\Relays;
use App\Ai\Prompts\Section;
use App\Ai\Tools\Contracts\Performs;
use App\Ai\Tools\Contracts\WritesData;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Contracts\HasMiddleware;

/*
 * Spec 042: every Concierge and Advisor turn is guarded (FR-001); every write
 * tool says what it does, so a reply claiming it can be checked (research R7);
 * and every section that carries hotel or guest values is marked, so the live
 * leak check compares replies only with what the platform wrote (research R5).
 */

it('guards both agents', function (string $agent) {
    $interfaces = class_implements($agent);

    expect(isset($interfaces[HasMiddleware::class]))->toBeTrue("{$agent} must implement HasMiddleware")
        ->and(isset($interfaces[GuardedAgent::class]))->toBeTrue("{$agent} must implement GuardedAgent");

    $middleware = (new ReflectionClass($agent))->newInstanceWithoutConstructor()->middleware();

    expect(collect($middleware)->contains(fn ($item) => $item instanceof GuardrailMiddleware))->toBeTrue("{$agent} must return a GuardrailMiddleware");
})->with([GuestConciergeAgent::class, AdminAdvisorAgent::class]);

it('declares what every write tool does', function () {
    $missing = collect(File::files(app_path('Ai/Tools')))
        ->map(fn ($file) => 'App\\Ai\\Tools\\'.$file->getFilenameWithoutExtension())
        ->filter(fn (string $class) => class_exists($class) && is_subclass_of($class, WritesData::class))
        ->filter(fn (string $class) => (new ReflectionClass($class))->getAttributes(Performs::class) === [])
        ->values()
        ->all();

    expect($missing)->toBe([], 'Write tools without #[Performs]: '.implode(', ', $missing));
});

/**
 * Two turn states with the same flags but different hotel and guest values:
 * a section whose text differs between them carries those values.
 *
 * @return array{0: object, 1: object}
 */
function griStates(string $agent): array
{
    if ($agent === 'concierge') {
        $state = fn (string $name, string $hotel, string $word) => new ConciergeTurnState(
            guestFirstName: $name,
            hotelName: $hotel,
            today: "Friday, 2027-04-0{$word[0]}",
            isVip: true,
            persona: ["Introduce yourself by the name \"{$word}\"."],
            pitchOffer: ['name' => "{$word} tour", 'reason' => "{$word} reason"],
            proactiveMessages: ["- Fri 09:00: \"{$word}\""],
            memories: ["- [preference] {$word}."],
            hasOfferedRecommendations: true,
            offeredTools: ['KnowledgeSearchTool', 'GetActivitiesTool'],
            hasActiveReservation: true,
            screenedMessage: true,
        );

        return [$state('Lina', 'Palm Bay', '2nd'), $state('Omar', 'Sea View', '3rd')];
    }

    $state = fn (string $name, string $hotel, string $today) => new AdvisorTurnState(
        adminName: $name, hotelName: $hotel, today: $today, locale: 'en', hasImage: true,
        offeredTools: ['KnowledgeSearchTool', 'GetReportTool'], screenedMessage: true,
    );

    return [$state('Sara', 'Palm Bay', '2027-03-10'), $state('Omar', 'Sea View', '2027-04-02')];
}

it('marks every section that carries hotel or guest values', function (string $agent, array $sections) {
    [$a, $b] = griStates($agent);

    foreach ($sections as $section) {
        /** @var Section $section */
        if ($section->appliesTo($a) && $section->text($a) !== $section->text($b)) {
            expect(PromptAssembler::carriesTurnText($section))->toBeTrue("{$agent} section {$section->name()} carries hotel or guest values: mark it #[TurnText]");
        }
    }
})->with([
    'concierge' => ['concierge', ConciergePrompt::sections()],
    'advisor' => ['advisor', AdvisorPrompt::sections()],
]);

it('relays only wording its section actually says', function (string $agent, array $sections) {
    foreach ($sections as $section) {
        $text = preg_replace('/\s+/', ' ', $section->text(griStates($agent)[0]));

        foreach ((new ReflectionClass($section))->getAttributes(Relays::class) as $attribute) {
            foreach ($attribute->newInstance()->phrases as $phrase) {
                expect(str_contains($text, $phrase))->toBeTrue("{$section->name()} relays wording it does not say: {$phrase}");
            }
        }
    }
})->with([
    'concierge' => ['concierge', ConciergePrompt::sections()],
    'advisor' => ['advisor', AdvisorPrompt::sections()],
]);
