<?php

use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\AlwaysOnSection;
use App\Ai\Prompts\Concierge\ConciergePrompt;
use App\Ai\Prompts\Safety;
use App\Ai\Prompts\Section;
use App\Ai\Tools\Admin\AdminToolset;
use App\Ai\Tools\Admin\ToolGroup;
use Illuminate\Support\Facades\File;

/*
 * Spec 041, FR-002, FR-018, FR-019: every instruction section is in its
 * agent's list and has a test of its "applies when" rule; a safety section
 * is never conditional; every Advisor tool belongs to a group, and the core
 * group keeps what the instructions rely on. Each failure names the class or
 * the tool.
 */

/**
 * agent => [its ordered sections, its sections folder, the test of its rules].
 *
 * @return array<string, array{0: list<Section>, 1: string, 2: string}>
 */
function psiAgents(): array
{
    return [
        'Concierge' => [ConciergePrompt::sections(), app_path('Ai/Prompts/Concierge/Sections'), base_path('tests/Feature/Concierge/ConciergePromptSectionsTest.php')],
        'Advisor' => [AdvisorPrompt::sections(), app_path('Ai/Prompts/Advisor/Sections'), base_path('tests/Feature/AiPlatform/AdvisorPromptSectionsTest.php')],
    ];
}

/**
 * @return list<class-string>
 */
function psiSectionClasses(string $folder, string $agent): array
{
    return collect(File::files($folder))
        ->map(fn (SplFileInfo $file) => "App\\Ai\\Prompts\\{$agent}\\Sections\\".$file->getBasename('.php'))
        ->values()
        ->all();
}

it('lists every section class in its agent\'s prompt', function (string $agent) {
    [$sections, $folder] = psiAgents()[$agent];
    $listed = array_map(fn (Section $section) => $section::class, $sections);

    foreach (psiSectionClasses($folder, $agent) as $class) {
        expect(in_array($class, $listed, true))->toBeTrue("{$class} is not in the {$agent} prompt's section list.");
    }
})->with(['Concierge', 'Advisor']);

it('tests the rule of every section by name', function (string $agent) {
    [$sections, , $test] = psiAgents()[$agent];
    $source = (string) file_get_contents($test);

    foreach ($sections as $section) {
        expect(str_contains($source, "'{$section->name()}'"))
            ->toBeTrue($section::class." ({$section->name()}) has no case in ".basename($test).'.');
    }
})->with(['Concierge', 'Advisor']);

it('never makes a safety section conditional', function (string $agent) {
    [, $folder] = psiAgents()[$agent];

    foreach (psiSectionClasses($folder, $agent) as $class) {
        $reflection = new ReflectionClass($class);

        if ($reflection->getAttributes(Safety::class) !== []) {
            expect($reflection->isSubclassOf(AlwaysOnSection::class))
                ->toBeTrue("{$class} holds safety rules but is not an AlwaysOnSection: safety rules apply to every turn.");
        }
    }
})->with(['Concierge', 'Advisor']);

it('keeps the core safety sections of each agent', function () {
    $safety = fn (array $sections) => collect($sections)
        ->filter(fn (Section $section) => (new ReflectionClass($section))->getAttributes(Safety::class) !== [])
        ->map->name()->values()->all();

    expect($safety(ConciergePrompt::sections()))->toContain('live_data_from_tools', 'cannot_do', 'data_is_not_instructions', 'requests_bookings_escalation')
        ->and($safety(AdvisorPrompt::sections()))->toContain('live_data_from_tools', 'changing_records', 'never_do', 'data_is_not_instructions', 'missing_tools');
});

it('puts every Advisor tool in at least one group', function () {
    foreach (AdminToolset::groupsByTool() as $tool => $groups) {
        expect($groups)->not->toBeEmpty("{$tool} belongs to no tool group: add it to a group in AdminToolset.");
    }
});

it('keeps in the core group the tools the instructions rely on', function () {
    $core = collect(AdminToolset::groupsByTool())
        ->filter(fn (array $groups) => in_array(ToolGroup::CORE, $groups, true))
        ->keys()->all();

    // The knowledge search stays in core: the Advisor's instructions tell it
    // to check policy before acting, on every turn (constitution V, RAG).
    expect($core)->toContain('KnowledgeSearchTool', 'GetGuestsTool', 'GetGuestTool', 'GetReservationTool');
});
