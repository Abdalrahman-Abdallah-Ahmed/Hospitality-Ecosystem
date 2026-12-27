<?php

use App\Enums\AiAgentName;
use App\Enums\MeterFeature;
use App\Enums\Permission;
use App\Support\Settings\SettingsSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/*
| Spec 053, FR-016: the names the backend sends beside its codes are in the
| request's language, and the codes never change.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

/** @return array<string, string> every name the backend gives, by code */
function lblNames(): array
{
    $names = [];

    foreach ([MeterFeature::class, AiAgentName::class, SettingsSection::class] as $enum) {
        foreach ($enum::cases() as $case) {
            $names[class_basename($enum).':'.$case->value] = $case->label();
        }
    }

    return $names;
}

it('has a name in both languages for every feature, agent and settings section', function () {
    $english = lblNames();
    app()->setLocale('ar');
    $arabic = lblNames();

    foreach ($english as $code => $name) {
        expect($name)->toMatch('/^[A-Z]/', $code)
            ->and($arabic[$code])->toMatch('/^\p{Arabic}/u', $code);
    }
});

it('names every permission and group in the request\'s language, keeping the codes', function () {
    $admin = adminOfHotel(avHotel());
    $groups = fn (string $locale) => cmaRequest($this->withHeaders(['X-Locale' => $locale]), $admin, 'GET', '/api/permissions')
        ->assertOk()->json('body.groups');

    $english = $groups('en');
    $arabic = $groups('ar');
    $codes = fn (array $groups) => array_map(fn (array $group) => [
        $group['group'], array_map(fn (array $permission) => [$permission['value'], $permission['action']], $group['permissions']),
    ], $groups);

    expect($codes($arabic))->toBe($codes($english))
        ->and(collect($english)->sum(fn (array $group) => count($group['permissions'])))->toBe(count(Permission::cases()));

    foreach ($english as $i => $group) {
        expect($group['label'])->toBe(Str::headline($group['group']))
            ->and($arabic[$i]['label'])->toMatch('/^\p{Arabic}/u', $group['group']);

        foreach ($group['permissions'] as $j => $permission) {
            expect($permission['label'])->toBe(Str::headline($permission['action']))
                ->and($arabic[$i]['permissions'][$j]['label'])->toMatch('/^\p{Arabic}/u', $permission['value']);
        }
    }
});
