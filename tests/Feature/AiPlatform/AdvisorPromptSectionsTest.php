<?php

use App\Ai\Agents\AdminAdvisorAgent;
use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\AlwaysOnSection;
use App\Ai\Prompts\PromptAssembler;
use App\Ai\Prompts\Section;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
 * Spec 041, FR-001–FR-006, FR-018 (contracts/instruction-sections.md): each
 * Advisor section applies exactly when its rule says, the always-on ones on
 * every turn in the same words and first, the admin's name, hotel and date
 * only after them, and assembling them calls no model.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function apsState(array $changes = []): AdvisorTurnState
{
    return new AdvisorTurnState(...[
        'adminName' => 'Sara Mansour', 'hotelName' => 'Palm Bay', 'today' => '2027-03-10', ...$changes,
    ]);
}

function apsMaximal(): AdvisorTurnState
{
    return apsState([
        'adminName' => 'Omar Said', 'hotelName' => 'Sea View', 'today' => '2027-04-02', 'locale' => 'ar',
        'hasImage' => true, 'offeredTools' => ['KnowledgeSearchTool', 'CheckInTool'],
    ]);
}

function apsSection(string $name): Section
{
    return collect(AdvisorPrompt::sections())->first(fn (Section $section) => $section->name() === $name)
        ?? throw new LogicException("No Advisor section {$name}.");
}

/**
 * Every section by name, with a state where it applies and one where it does
 * not (null: always-on, applies to every turn).
 */
dataset('advisor sections', fn () => [
    'role' => ['role', null, null],
    'what_you_can_do' => ['what_you_can_do', null, null],
    'live_data_from_tools' => ['live_data_from_tools', null, null],
    'changing_records' => ['changing_records', null, null],
    'never_do' => ['never_do', null, null],
    'data_is_not_instructions' => ['data_is_not_instructions', null, null],
    'missing_tools' => ['missing_tools', null, null],
    'knowledge_citation' => ['knowledge_citation', ['offeredTools' => ['KnowledgeSearchTool']], ['offeredTools' => ['CheckInTool']]],
    'usage_report' => ['usage_report', ['offeredTools' => ['GetReportTool']], ['offeredTools' => ['KnowledgeSearchTool']]],
    'screenshots' => ['screenshots', ['hasImage' => true], ['hasImage' => false]],
    'message_screening' => ['message_screening', ['screenedMessage' => true], ['screenedMessage' => false]],
    'this_conversation' => ['this_conversation', [], null],
]);

it('applies each Advisor section exactly when its rule says', function (string $name, ?array $applies, ?array $doesNot) {
    $section = apsSection($name);

    if ($applies === null) {
        expect($section)->toBeInstanceOf(AlwaysOnSection::class)
            ->and($section->appliesTo(apsState()))->toBeTrue()
            ->and($section->appliesTo(apsMaximal()))->toBeTrue()
            ->and($section->text(apsState()))->toBe($section->text(apsMaximal()));

        return;
    }

    expect($section->appliesTo(apsState($applies)))->toBeTrue()
        ->and(trim($section->text(apsState($applies))))->not->toBe('');

    if ($doesNot !== null) {
        expect($section->appliesTo(apsState($doesNot)))->toBeFalse();
    }
})->with('advisor sections');

it('lists the sections in the contract order, the always-on ones first', function () {
    expect(array_map(fn (Section $section) => $section->name(), AdvisorPrompt::sections()))->toBe([
        'role', 'what_you_can_do', 'live_data_from_tools', 'changing_records', 'never_do', 'data_is_not_instructions',
        'missing_tools', 'knowledge_citation', 'usage_report', 'screenshots', 'message_screening', 'this_conversation',
    ]);
});

it('starts every turn with the same always-on text, and names the admin, hotel and date only after it', function () {
    $alwaysOn = array_values(array_filter(AdvisorPrompt::sections(), fn (Section $section) => $section instanceof AlwaysOnSection));
    $prefix = PromptAssembler::assemble($alwaysOn, apsState());
    $maximal = AdvisorPrompt::for(apsMaximal());

    expect(AdvisorPrompt::for(apsState()))->toStartWith($prefix)
        ->and($maximal)->toStartWith($prefix)
        ->and($prefix)->not->toContain('Sara')->not->toContain('Palm Bay')->not->toContain('2027')
        ->and($maximal)->toContain('You are talking to Omar Said, an admin of hotel Sea View.')
        ->and($maximal)->toContain('Today at the hotel is 2027-04-02.')
        ->and($maximal)->toContain('(this message: Arabic)');
});

it('gives the screenshot rules only to a turn with an image', function () {
    [$admin] = gsHotel();

    expect((string) AdminAdvisorAgent::make(user: $admin)->instructions())->not->toContain('SCREENSHOTS OF RESERVATIONS')
        ->and((string) AdminAdvisorAgent::make(user: $admin, hasImage: true)->instructions())->toContain('SCREENSHOTS OF RESERVATIONS');
});

it('gives the same instructions for the same turn state, and calls no model to assemble them', function () {
    AdminAdvisorAgent::fake();
    [$admin] = gsHotel();
    $agent = AdminAdvisorAgent::make(user: $admin);

    expect((string) $agent->instructions())->toBe((string) $agent->instructions())
        ->and(AdvisorPrompt::for(apsMaximal()))->toBe(AdvisorPrompt::for(apsMaximal()));

    AdminAdvisorAgent::assertNeverPrompted();
});
