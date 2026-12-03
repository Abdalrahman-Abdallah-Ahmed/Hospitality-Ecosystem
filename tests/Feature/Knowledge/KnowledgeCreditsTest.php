<?php

use App\Ai\Agents\DocumentVisionAgent;
use App\Enums\CreditGrantSource;
use App\Enums\CreditScope;
use App\Models\CreditGrant;
use App\Models\KnowledgeDocument;
use App\Services\Billing\CreditLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

/*
| Spec 035, US2 / US7: knowledge indexing spends a hotel's onboarding
| allowance first; with that and the account both empty, it stops.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake('local');
    knFakeEmbeddings();
    crRates(['knowledge_pages_read' => 1, 'embeddings_generated' => 1]);
});

function kcUpload($test, $user, string $fixture = 'sign.png'): KnowledgeDocument
{
    $id = $test->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($user, 'sanctum')
        ->post('/api/knowledge-documents', ['file' => knUpload($fixture), 'title' => $fixture], ['Accept' => 'application/json'])
        ->assertCreated()->json('body.id');

    return KnowledgeDocument::withoutGlobalScope('hotel')->findOrFail($id);
}

function kcOnboarding(string $hotelId): CreditGrant
{
    return CreditGrant::query()->where('hotel_id', $hotelId)->where('scope', CreditScope::KNOWLEDGE)->sole();
}

it('indexes on the onboarding allowance when the account has no credits', function () {
    [$admin, $hotel] = knHotel();
    crDrain($hotel->hotelGroup);
    knFakeVision([['page' => 1, 'text' => 'SPA OPEN', 'description' => 'A sign.']]);

    $document = kcUpload($this, $admin);

    expect($document->status->value)->toBe('indexed')
        ->and(kcOnboarding($hotel->id)->remaining)->toBeLessThan(500)
        ->and(crAvailable($hotel->hotelGroup))->toBe(0);
});

it('fails with credits_exhausted when both are empty, and indexes on reindex after a grant', function () {
    [$admin, $hotel] = knHotel();
    crDrain($hotel->hotelGroup);
    app(CreditLedger::class)->expire(kcOnboarding($hotel->id));
    DocumentVisionAgent::fake()->preventStrayPrompts();

    $document = kcUpload($this, $admin);

    expect($document->failure_code->value)->toBe('credits_exhausted')
        ->and($document->error)->toBe(__('billing.credits_exhausted'));

    app(CreditLedger::class)->grant($hotel->hotel_group_id, CreditGrantSource::TOPUP, 100, now()->addYear(), 'topup:kc');
    knFakeVision([['page' => 1, 'text' => 'SPA OPEN', 'description' => 'A sign.']]);

    $this->withHeaders(['X-API-KEY' => 'test-api-key'])->actingAs($admin, 'sanctum')
        ->postJson("/api/knowledge-documents/{$document->id}/reindex")
        ->assertSuccessful();

    expect($document->fresh()->status->value)->toBe('indexed');
});
