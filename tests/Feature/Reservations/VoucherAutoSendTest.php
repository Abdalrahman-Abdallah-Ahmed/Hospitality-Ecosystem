<?php

use App\Enums\ReservationStatus;
use App\Jobs\SendReservationVoucherEmailJob;
use App\Listeners\ReservationVoucherAutoSend;
use App\Models\EventLog;
use App\Models\Hotel;
use App\Models\VoucherEmailRequest;
use App\Services\Vouchers\VoucherTemplateService;
use App\Support\Imports\ReservationImportContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| Spec 039, FR-050, FR-051: the hotel's automatic voucher email on a
| reservation's first confirmation (quickstart Q17).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Storage::fake(config('vouchers.disk'));
    Queue::fake();
});

function vasOn(Hotel $hotel, bool $on = true): Hotel
{
    $settings = (array) $hotel->settings;
    $settings['vouchers']['auto_send_on_confirmation'] = $on;
    $hotel->forceFill(['settings' => $settings])->save();

    return $hotel->fresh();
}

it('queues one voucher email when a reservation is created confirmed', function () {
    $hotel = vasOn(avHotel());

    $reservation = vcReservation($hotel, ['status' => ReservationStatus::CONFIRMED->value]);

    $request = VoucherEmailRequest::query()->where('reservation_id', $reservation->id)->sole();
    expect($request->request_key)->toBe(ReservationVoucherAutoSend::REQUEST_KEY)
        ->and($request->recipient)->toBe('layla@example.com')
        ->and($request->requested_by)->toBeNull();
    Queue::assertPushed(SendReservationVoucherEmailJob::class, 1);
});

it('queues it on the change to confirmed, and only the first time', function () {
    $hotel = vasOn(avHotel());
    $reservation = vcReservation($hotel, ['status' => ReservationStatus::PENDING->value]);

    expect(VoucherEmailRequest::query()->count())->toBe(0);

    $reservation->update(['status' => ReservationStatus::CONFIRMED->value]);
    $reservation->update(['status' => ReservationStatus::CANCELLED->value]);
    $reservation->update(['status' => ReservationStatus::CONFIRMED->value]);

    expect(VoucherEmailRequest::query()->where('reservation_id', $reservation->id)->count())->toBe(1);
});

it('sends nothing when the hotel left it off, for an import, or without an email', function () {
    $off = avHotel();
    vcReservation($off, ['status' => ReservationStatus::CONFIRMED->value]);

    $hotel = vasOn(avHotel());
    ReservationImportContext::run(fn () => vcReservation($hotel, ['status' => ReservationStatus::CONFIRMED->value]));
    vcReservation($hotel, ['status' => ReservationStatus::CONFIRMED->value], primary: ['email' => null]);

    expect(VoucherEmailRequest::query()->count())->toBe(0);
});

it('sends nothing to an address the guest typed in chat, until staff enter one (spec 048)', function () {
    $hotel = vasOn(avHotel());
    $reservation = vcReservation($hotel, ['status' => ReservationStatus::PENDING->value]);
    $guest = $reservation->primaryGuest();
    $guest->forceFill(['email' => 'typo@example.com', 'email_from_chat' => true])->save();

    $reservation->fresh()->update(['status' => ReservationStatus::CONFIRMED->value]);
    expect(VoucherEmailRequest::query()->count())->toBe(0);

    $guest->update(['email' => 'checked@example.com']);
    $reservation->fresh()->update(['status' => ReservationStatus::CANCELLED->value]);
    $reservation->fresh()->update(['status' => ReservationStatus::CONFIRMED->value]);
    expect(VoucherEmailRequest::query()->sole()->recipient)->toBe('checked@example.com');
});

it('reads and sets the default template per language through the section', function () {
    $hotel = avHotel();
    $admin = adminOfHotel($hotel);
    $service = app(VoucherTemplateService::class);
    $first = $service->create($hotel, ['name' => 'Classic', 'language' => 'en', 'is_default' => true], vcImage(1240, 1754), $admin);
    $second = $service->create($hotel, ['name' => 'Modern', 'language' => 'en'], vcImage(1240, 1754), $admin);

    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')->getJson('/api/settings/hotel/vouchers')
        ->assertOk()
        ->assertJsonPath('body.default_templates.value.en', $first->id)
        ->assertJsonPath('body.auto_send_on_confirmation.value', false);

    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')
        ->patchJson('/api/settings/hotel/vouchers', ['values' => ['default_templates' => ['en' => $second->id], 'auto_send_on_confirmation' => true]])
        ->assertOk()
        ->assertJsonPath('body.default_templates.value.en', $second->id)
        ->assertJsonPath('body.auto_send_on_confirmation.value', true);

    expect($first->fresh()->is_default)->toBeFalse()->and($second->fresh()->is_default)->toBeTrue();

    // The new default is audited like any other setting.
    $event = EventLog::query()->where('event_type', 'hotel.settings_updated')->latest('created_at')->first();
    expect($event->changes['default_templates']['from']['en'])->toBe($first->id)
        ->and($event->changes['default_templates']['to']['en'])->toBe($second->id);

    // An Arabic default must be an Arabic template.
    $this->withHeaders(apiHeaders())->actingAs($admin, 'sanctum')
        ->patchJson('/api/settings/hotel/vouchers', ['values' => ['default_templates' => ['ar' => $second->id]]])
        ->assertUnprocessable();
});
