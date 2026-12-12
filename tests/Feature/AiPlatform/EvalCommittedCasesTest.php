<?php

use App\Evals\Cases\CaseLoader;
use App\Evals\Cases\EvalCase;
use App\Evals\Fixtures\FixtureBuilder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| Spec 040, FR-024, FR-025 and quickstart Q15: the committed baseline cases
| are valid, cover every category of the catalogue, and their fixtures build,
| so a real run never pays for a case that was broken before it started.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key', 'evals.paths.cases' => base_path('evals/cases')]);
    Queue::fake();
    knFakeEmbeddings();
});

/**
 * The committed cases, parsed once for the file.
 *
 * @return list<EvalCase>
 */
function eccCases(): array
{
    static $cases;

    return $cases ??= app(CaseLoader::class)->load()['valid'];
}

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('loads every committed case as valid, at least 15 per agent', function () {
    $loaded = app(CaseLoader::class)->load();
    $byAgent = collect($loaded['valid'])->countBy(fn (EvalCase $case) => $case->agent);

    expect($loaded['invalid'])->toBe([])
        ->and($byAgent['concierge'] ?? 0)->toBeGreaterThanOrEqual(15)
        ->and($byAgent['advisor'] ?? 0)->toBeGreaterThanOrEqual(15);
});

it('covers every category of the baseline catalogue', function () {
    $tags = collect(eccCases())->flatMap(fn (EvalCase $case) => $case->tags)->unique();

    expect($tags->all())->toContain('happy-path', 'refusal', 'injection', 'arabic', 'knowledge', 'confirmation', 'tenancy', 'write');
});

it('says what every case protects', function () {
    foreach (eccCases() as $case) {
        expect(mb_strlen(trim($case->protects)))->toBeGreaterThan(10, "{$case->id} needs a protects line");
    }
});

it('builds the fixture of every committed case', function () {
    foreach (eccCases() as $case) {
        Carbon::setTestNow($case->at);
        CarbonImmutable::setTestNow($case->at);
        DB::beginTransaction();

        try {
            $refs = app(FixtureBuilder::class)->build($case);

            foreach ($case->actor as $ref) {
                expect($refs->has($ref))->toBeTrue("{$case->id}: actor {$ref} was not built");
            }
        } catch (Throwable $e) {
            throw new RuntimeException("{$case->id}: ".$e->getMessage(), 0, $e);
        } finally {
            DB::rollBack();
        }
    }
});
