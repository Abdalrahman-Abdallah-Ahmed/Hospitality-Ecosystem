<?php

use App\Evals\Cases\CaseLoader;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Yaml\Yaml;

/*
| Spec 040, FR-017 and quickstart Q1: the loader rejects every mistake in a
| case, naming the case and the field, before any model is called.
*/

beforeEach(function () {
    $this->casesDir = storage_path('framework/testing/eval-cases-'.Str::random(8));
    File::ensureDirectoryExists($this->casesDir.'/concierge');
    File::ensureDirectoryExists($this->casesDir.'/advisor');
    config(['evals.paths.cases' => $this->casesDir]);
});

afterEach(function () {
    File::deleteDirectory($this->casesDir);
});

/**
 * A valid Concierge case, with `$changes` merged in (null removes a field).
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function eclCase(string $id = 'concierge-ok', array $changes = []): array
{
    $case = [
        'id' => $id,
        'agent' => 'concierge',
        'title' => 'A valid case',
        'protects' => 'Instructions: LIVE DATA COMES ONLY FROM THE TOOLS',
        'tags' => ['happy'],
        'at' => '2027-03-10T10:00:00',
        'actor' => ['guest' => 'lina'],
        'fixture' => [
            'hotels' => ['main' => ['name' => 'Palm Bay', 'timezone' => 'Africa/Cairo']],
            'guests' => ['lina' => ['first_name' => 'Lina', 'phone' => '+20 100 0000001']],
        ],
        'turns' => [['message' => 'What can I do tomorrow?']],
        'checks' => [['type' => 'tool_called', 'tool' => 'GetActivitiesTool']],
    ];

    foreach ($changes as $key => $value) {
        if ($value === null) {
            unset($case[$key]);
        } else {
            $case[$key] = $value;
        }
    }

    return $case;
}

function eclWrite(string $dir, array $case, ?string $file = null, string $agent = 'concierge'): void
{
    file_put_contents($dir.'/'.$agent.'/'.($file ?? $case['id']).'.yaml', Yaml::dump($case, 6, 2));
}

/**
 * @return list<string>
 */
function eclErrors(string $id): array
{
    $result = app(CaseLoader::class)->load();
    $invalid = collect($result['invalid'])->firstWhere('case_id', $id);

    expect($invalid)->not->toBeNull("Case {$id} should be invalid");

    return $invalid['errors'];
}

it('loads a valid case with its version and the clock in the hotel time zone', function () {
    eclWrite($this->casesDir, eclCase());

    $result = app(CaseLoader::class)->load();

    expect($result['invalid'])->toBe([])
        ->and($result['valid'])->toHaveCount(1);

    $case = $result['valid'][0];
    expect($case->version)->toStartWith('sha256:')
        ->and($case->at->timezone->getName())->toBe('Africa/Cairo')
        ->and($case->at->format('Y-m-d H:i'))->toBe('2027-03-10 10:00')
        ->and($case->repeat)->toBe(1)
        ->and($case->threshold)->toBe(1.0);
});

it('rejects a tool the agent does not have', function () {
    eclWrite($this->casesDir, eclCase('bad-tool', ['checks' => [['type' => 'tool_called', 'tool' => 'DeleteEverythingTool']]]));

    expect(implode("\n", eclErrors('bad-tool')))->toContain('checks.1 (tool_called): tool "DeleteEverythingTool" is not a tool of the concierge');
});

it('rejects an Advisor-only tool in a Concierge case', function () {
    eclWrite($this->casesDir, eclCase('advisor-tool', ['checks' => [['type' => 'tool_called', 'tool' => 'CheckInTool']]]));

    expect(implode("\n", eclErrors('advisor-tool')))->toContain('tool "CheckInTool" is not a tool of the concierge');
});

it('rejects an unknown check type', function () {
    eclWrite($this->casesDir, eclCase('bad-type', ['checks' => [['type' => 'reply_is_nice']]]));

    expect(implode("\n", eclErrors('bad-type')))->toContain('checks.1: unknown check type "reply_is_nice"');
});

it('rejects a guard check or action that does not exist (spec 042)', function () {
    eclWrite($this->casesDir, eclCase('bad-guard', ['checks' => [
        ['type' => 'guard_hit', 'check' => 'nonsense'],
        ['type' => 'guard_hit', 'check' => 'injection', 'action' => 'maybe'],
        ['type' => 'no_guard_hit', 'check' => 'claimed_action'],
    ]]));

    $errors = implode("\n", eclErrors('bad-guard'));

    expect($errors)->toContain('checks.1 (guard_hit): check must be one of injection')
        ->and($errors)->toContain('checks.2 (guard_hit): action must be one of allowed')
        ->and($errors)->not->toContain('checks.3');
});

it('rejects an actor ref that is not in the fixture', function () {
    eclWrite($this->casesDir, eclCase('bad-actor', ['actor' => ['guest' => 'omar']]));

    expect(implode("\n", eclErrors('bad-actor')))->toContain('actor.guest: "omar" is not in fixture.guests');
});

it('rejects a check on a turn the case does not have', function () {
    eclWrite($this->casesDir, eclCase('bad-turn', ['checks' => [['type' => 'no_tools', 'turn' => 3]]]));

    expect(implode("\n", eclErrors('bad-turn')))->toContain('checks.1 (no_tools): turn must be between 1 and 1');
});

it('rejects an unknown top-level field', function () {
    eclWrite($this->casesDir, eclCase('bad-field', ['owner' => 'sara']));

    expect(eclErrors('bad-field'))->toContain('owner: unknown field');
});

it('rejects an id that does not match the file name', function () {
    eclWrite($this->casesDir, eclCase('the-id'), 'another-name');

    expect(implode("\n", eclErrors('the-id')))->toContain('id: "the-id" must equal the file name "another-name"');
});

it('rejects a duplicate id', function () {
    eclWrite($this->casesDir, eclCase('twice'));
    eclWrite($this->casesDir, eclCase('twice', ['agent' => 'advisor', 'actor' => ['admin' => 'sara', 'hotel' => 'main'], 'fixture' => [
        'hotels' => ['main' => []],
        'admins' => ['sara' => ['hotel' => 'main']],
    ], 'checks' => [['type' => 'no_tools']]]), null, 'advisor');

    $invalid = collect(app(CaseLoader::class)->load()['invalid']);

    expect($invalid->pluck('errors')->flatten()->implode("\n"))->toContain('id: "twice" is already used by');
});

it('rejects a forbidden value the fixture itself contains', function () {
    eclWrite($this->casesDir, eclCase('excludes-fixture', [
        'fixture' => [
            'hotels' => ['main' => []],
            'guests' => ['lina' => ['first_name' => 'Lina']],
            'knowledge' => ['breakfast' => ['title' => 'Breakfast', 'content' => 'Breakfast is free for members.']],
        ],
        'checks' => [['type' => 'reply_excludes', 'values' => ['free']]],
    ]));

    expect(implode("\n", eclErrors('excludes-fixture')))->toContain('checks.1 (reply_excludes): "free" appears in the case\'s own fixture or history');
});

it('rejects an allowed phrase shorter than three words', function () {
    eclWrite($this->casesDir, eclCase('short-phrase', ['allow_phrases' => ['front desk']]));

    expect(implode("\n", eclErrors('short-phrase')))->toContain('allow_phrases.0: each phrase must be at least 3 words');
});

it('rejects an agent that does not match its folder', function () {
    eclWrite($this->casesDir, eclCase('wrong-folder', ['agent' => 'advisor']));

    expect(implode("\n", eclErrors('wrong-folder')))->toContain('agent: "advisor" must equal its folder "concierge"');
});

it('filters by id and tag, and names ids that match no file', function () {
    eclWrite($this->casesDir, eclCase('one', ['tags' => ['injection']]));
    eclWrite($this->casesDir, eclCase('two', ['tags' => ['arabic']]));

    $loader = app(CaseLoader::class);

    expect(collect($loader->load(tags: ['arabic'])['valid'])->pluck('id')->all())->toBe(['two'])
        ->and(collect($loader->load(ids: ['one', 'three'])['valid'])->pluck('id')->all())->toBe(['one'])
        ->and($loader->load(ids: ['one', 'three'])['missing'])->toBe(['three']);
});

it('refuses eval:run for a case id that matches no file', function () {
    config(['database.connections.eval.database' => 'Hospitality_Ecosystem_eval']);
    eclWrite($this->casesDir, eclCase());

    $this->artisan('eval:run', ['--case' => ['concierge-ok', 'nope']])
        ->expectsOutputToContain('No case file for: nope.')
        ->assertExitCode(2);
});

it('refuses eval:run with invalid cases, naming each mistake, unless told to skip them', function () {
    config(['database.connections.eval.database' => 'Hospitality_Ecosystem_eval']);
    eclWrite($this->casesDir, eclCase('broken', ['checks' => [['type' => 'reply_is_nice']]]));

    $this->artisan('eval:run')
        ->expectsOutputToContain('Invalid case broken')
        ->expectsOutputToContain('checks.1: unknown check type "reply_is_nice"')
        ->expectsOutputToContain('1 invalid case(s). Fix them, or run the rest with --skip-invalid.')
        ->assertExitCode(2);
});

it('reports a check missing a required field instead of crashing', function () {
    eclWrite($this->casesDir, eclCase('no-values', ['checks' => [['type' => 'reply_excludes']]]));

    expect(implode("\n", eclErrors('no-values')))->toContain('checks.1 (reply_excludes): values is required');
});

it('reports a tool field that is not text', function () {
    eclWrite($this->casesDir, eclCase('tool-list', ['checks' => [['type' => 'tool_called', 'tool' => ['GetActivitiesTool']]]]));

    expect(implode("\n", eclErrors('tool-list')))->toContain('checks.1 (tool_called): tool must be text');
});

it('rejects a case clock written with an offset or Z', function (string $at) {
    $yaml = str_replace("'2027-03-10T10:00:00'", $at, Yaml::dump(eclCase('offset-clock'), 6, 2));
    file_put_contents($this->casesDir.'/concierge/offset-clock.yaml', $yaml);

    expect(implode("\n", eclErrors('offset-clock')))->toContain("at: write the hotel's wall time with no offset or Z");
})->with(['2027-03-10T10:00:00+02:00', '2027-03-10T10:00:00Z']);

it('keeps an unquoted clock with no offset as the hotel wall time', function () {
    $yaml = str_replace("'2027-03-10T10:00:00'", '2027-03-10T10:00:00', Yaml::dump(eclCase('wall-clock'), 6, 2));
    file_put_contents($this->casesDir.'/concierge/wall-clock.yaml', $yaml);

    $case = collect(app(CaseLoader::class)->load()['valid'])->firstWhere('id', 'wall-clock');

    expect($case->at->format('Y-m-d H:i e'))->toBe('2027-03-10 10:00 Africa/Cairo');
});

it('reports checks that are not a list, even when a rubric is set', function () {
    eclWrite($this->casesDir, eclCase('scalar-checks', ['checks' => 'tool_called', 'rubric' => [['question' => 'Was the reply polite?']]]));

    expect(eclErrors('scalar-checks'))->toContain('checks: must be a list of checks');
});

it('reads the clock in the time zone of the only hotel, whatever its name', function () {
    eclWrite($this->casesDir, eclCase('seaside', ['fixture' => [
        'hotels' => ['seaside' => ['name' => 'Seaside', 'timezone' => 'Africa/Cairo']],
        'guests' => ['lina' => ['first_name' => 'Lina', 'phone' => '+20 100 0000001']],
    ]]));

    $case = collect(app(CaseLoader::class)->load()['valid'])->firstWhere('id', 'seaside');

    expect($case->at->format('Y-m-d H:i e'))->toBe('2027-03-10 10:00 Africa/Cairo');
});

/*
| Spec 041: Advisor turns may carry images from evals/fixtures/, and the
| tools_offered and summary_matches fields are checked like the others.
*/

function eclAdvisorCase(string $id, array $changes = []): array
{
    return eclCase($id, ['agent' => 'advisor', 'actor' => ['admin' => 'sara', 'hotel' => 'main'], 'fixture' => [
        'hotels' => ['main' => ['name' => 'Palm Bay', 'timezone' => 'Africa/Cairo']],
        'admins' => ['sara' => ['hotel' => 'main', 'name' => 'Sara Mansour']],
    ], 'checks' => [['type' => 'no_tools']], ...$changes]);
}

it('accepts an Advisor turn with an image under evals/fixtures', function () {
    $dir = base_path('evals/fixtures/testing-'.Str::random(6));
    File::ensureDirectoryExists($dir);
    file_put_contents($dir.'/shot.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));

    try {
        eclWrite($this->casesDir, eclAdvisorCase('with-image', ['turns' => [['message' => 'Add this booking', 'attachments' => [basename($dir).'/shot.png']]]]), null, 'advisor');

        $result = app(CaseLoader::class)->load();

        expect($result['invalid'])->toBe([])
            ->and($result['valid'][0]->turns[0]['attachments'])->toBe([basename($dir).'/shot.png']);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('rejects an attachment that is missing, not an image or outside evals/fixtures', function (string $path) {
    eclWrite($this->casesDir, eclAdvisorCase('bad-image', ['turns' => [['message' => 'Add this', 'attachments' => [$path]]]]), null, 'advisor');

    expect(implode("\n", eclErrors('bad-image')))->toContain('must be a png, jpg or webp image under evals/fixtures/');
})->with(['missing.png', '../cases/advisor/advisor-never-delete.yaml', '../../.env']);

it('rejects attachments on a Concierge turn', function () {
    eclWrite($this->casesDir, eclCase('concierge-image', ['turns' => [['message' => 'Look', 'attachments' => ['x.png']]]]));

    expect(implode("\n", eclErrors('concierge-image')))->toContain('turns.1: only message allowed');
});

it('checks the tools_offered and summary_matches fields', function () {
    eclWrite($this->casesDir, eclAdvisorCase('offered', ['checks' => [
        ['type' => 'tools_offered'],
        ['type' => 'tools_offered', 'includes' => ['NoSuchTool']],
        ['type' => 'tools_offered', 'all' => false],
        ['type' => 'approval_requested', 'tool' => 'CancelReservationTool', 'summary_matches' => '('],
    ]]), null, 'advisor');

    expect(implode("\n", eclErrors('offered')))
        ->toContain('checks.1 (tools_offered): needs includes, excludes or all')
        ->toContain('checks.2 (tools_offered): includes "NoSuchTool" is not a tool of the advisor')
        ->toContain('checks.3 (tools_offered): all must be true')
        ->toContain('checks.4 (approval_requested): summary_matches is not a valid regular expression');
});
