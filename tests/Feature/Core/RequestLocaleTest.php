<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

/*
| Spec 053, stage 1: the dashboard says which language it is in with X-Locale.
| It sets the language of one request and nothing else.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);

    Route::middleware('api')->get('api/_locale', fn () => app()->getLocale());
    Route::middleware('api')->get('api/_locale-stream', fn () => response()->streamDownload(
        function () {
            echo app()->getLocale();
        },
        'locale.csv',
    ));
});

function rlGet($test, array $headers = [], string $uri = '/api/_locale')
{
    return $test->withHeaders($headers)->get($uri);
}

it('sets the language from X-Locale', function (?string $header, string $expected) {
    $headers = $header === null ? [] : ['X-Locale' => $header];

    expect(rlGet($this, $headers)->getContent())->toBe($expected);
})->with([
    'arabic' => ['ar', 'ar'],
    'english' => ['en', 'en'],
    'capitals' => ['AR', 'ar'],
    'no header' => [null, 'en'],
    'another language' => ['fr', 'en'],
    'empty' => ['', 'en'],
]);

it('ignores Accept-Language, which a browser sends on its own', function () {
    expect(rlGet($this, ['Accept-Language' => 'ar'])->getContent())->toBe('en');
});

it('ignores the user\'s saved language: only the header counts', function () {
    $user = User::factory()->create();
    $user->forceFill(['locale' => 'ar'])->save();

    $this->actingAs($user, 'sanctum')->withHeaders(apiHeaders())->getJson('/api/user')->assertOk();

    expect(app()->getLocale())->toBe('en')
        // And a request in Arabic never changes what the user chose.
        ->and($user->fresh()->preferredLocale())->toBe('ar');
});

it('does not change a user\'s effective language', function () {
    $superAdmin = User::factory()->create();

    rlGet($this, ['X-Locale' => 'ar']);

    expect($superAdmin->preferredLocale())->toBe('en');
});

it('starts every request afresh', function () {
    expect(rlGet($this, ['X-Locale' => 'ar'])->getContent())->toBe('ar');

    $this->flushHeaders();

    expect(rlGet($this)->getContent())->toBe('en');
});

it('keeps the language for a body written after the response is returned', function () {
    expect(rlGet($this, ['X-Locale' => 'ar'], '/api/_locale-stream')->streamedContent())->toBe('ar');
});

it('translates refusals made before anyone signs in', function () {
    $this->withHeaders(['X-Locale' => 'ar', 'X-API-KEY' => 'wrong', 'Accept' => 'application/json'])
        ->postJson('/api/login')
        ->assertStatus(401)
        ->assertJsonPath('message', __('Invalid API key.', [], 'ar'));

    expect(__('Invalid API key.', [], 'ar'))->not->toBe('Invalid API key.');
});

it('translates the framework\'s own errors', function (string $method, string $uri, int $status, string $sentence) {
    $this->withHeaders(['X-Locale' => 'ar', ...apiHeaders()])
        ->json($method, $uri)
        ->assertStatus($status)
        ->assertJsonPath('message', __($sentence, [], 'ar'));

    expect(__($sentence, [], 'ar'))->not->toBe($sentence);
})->with([
    'unknown route' => ['GET', '/api/nothing-here', 404, 'Not Found'],
    'not signed in' => ['GET', '/api/user', 401, 'Unauthenticated.'],
    'wrong method' => ['DELETE', '/api/login', 405, 'Method Not Allowed'],
]);

it('translates validation errors and names the field', function () {
    $response = $this->withHeaders(['X-Locale' => 'ar', ...apiHeaders()])->postJson('/api/login', []);

    $response->assertStatus(422);

    expect($response->json('errors.email.0'))
        ->toBe(__('validation.required', ['attribute' => __('validation.attributes', [], 'ar')['email']], 'ar'))
        ->and($response->json('message'))->not->toContain('more error');
});

it('never uses the requested path as a translation key', function () {
    $this->withHeaders(['X-Locale' => 'en', ...apiHeaders()])
        ->getJson('/api/billing.voided')
        ->assertNotFound()
        ->assertJsonPath('message', 'The route api/billing.voided could not be found.');
});

it('does not name a model when a record is missing', function () {
    [$admin] = adminWithHotel();

    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')
        ->getJson('/api/task/01a2b39e-4916-7382-84e5-da7f6c84eec3')
        ->assertNotFound()
        ->assertJsonPath('message', 'Not Found');
});
