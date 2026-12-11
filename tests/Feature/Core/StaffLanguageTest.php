<?php

use App\Enums\Permission;
use App\Models\Hotel;
use App\Models\Task;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 039, FR-052, FR-053: each user's staff notices come in their own
| language, or their hotel's default (quickstart Q23).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
});

function slHotelLanguage(Hotel $hotel, string $language): void
{
    $hotel->forceFill(['settings' => ['general' => ['language' => $language]]])->save();
}

it('writes a user\'s notices in the language they chose', function () {
    $hotel = avHotel();
    $user = fdEmployee($hotel, [Permission::TASKS_UPDATE]);
    $user->forceFill(['locale' => 'ar'])->save();
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix lamp', 'created_by' => 'manual', 'status' => 'pending']);

    Notification::fake();
    Notification::send($user->fresh(), new TaskAssignedNotification($task));

    Notification::assertSentTo($user, TaskAssignedNotification::class, function (TaskAssignedNotification $notice, array $channels, $notifiable, string $locale) {
        return $locale === 'ar';
    });
    expect($user->fresh()->preferredLocale())->toBe('ar');
});

it('falls back to the hotel\'s default language, then English', function () {
    $hotel = avHotel();
    $user = fdEmployee($hotel, []);

    expect($user->preferredLocale())->toBe('en');

    slHotelLanguage($hotel, 'ar');
    expect($user->fresh()->preferredLocale())->toBe('ar');
});

it('renders the notice text and greeting in that language', function () {
    $hotel = avHotel();
    $user = fdEmployee($hotel, [Permission::TASKS_UPDATE]);
    $task = Task::create(['hotel_id' => $hotel->id, 'title' => 'Fix lamp', 'created_by' => 'manual', 'status' => 'pending']);
    $notice = new TaskAssignedNotification($task);

    app()->setLocale('ar');
    $arabic = $notice->toArray($user);
    $greeting = $notice->toMail($user)->greeting;
    app()->setLocale('en');
    $english = $notice->toArray($user);

    expect($arabic['title'])->toBe(__('notifications.task_assigned_title', ['title' => 'Fix lamp'], 'ar'))
        ->and($arabic['title'])->not->toBe($english['title'])
        ->and($greeting)->toBe(__('notifications.greeting', ['name' => $user->name], 'ar'));
});

it('returns the language with the profile and lets the user change it', function () {
    $hotel = avHotel();
    $user = fdEmployee($hotel, []);

    $this->withHeaders(apiHeaders())->actingAs($user, 'sanctum')->getJson('/api/user')
        ->assertOk()
        ->assertJsonPath('body.locale', 'en')
        ->assertJsonPath('body.locale_choice', null);

    $this->withHeaders(apiHeaders())->actingAs($user, 'sanctum')->patchJson('/api/settings/me', ['language' => 'ar'])
        ->assertOk()
        ->assertJsonPath('body.language', ['value' => 'ar', 'source' => 'user']);

    $this->withHeaders(apiHeaders())->actingAs($user, 'sanctum')->patchJson('/api/settings/me', ['language' => null])
        ->assertOk()
        ->assertJsonPath('body.language', ['value' => 'en', 'source' => 'hotel']);
});
