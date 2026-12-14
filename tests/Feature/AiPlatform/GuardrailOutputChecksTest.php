<?php

use App\Ai\Guardrails\Checks\ClaimedActionGuard;
use App\Ai\Guardrails\Checks\InstructionLeakGuard;
use App\Ai\Guardrails\Checks\InternalLabelGuard;
use App\Ai\Guardrails\Checks\ReplyLanguageGuard;
use App\Ai\Guardrails\Checks\UnsupportedFactGuard;
use App\Ai\Guardrails\TurnEvidence;
use App\Ai\Prompts\Advisor\AdvisorPrompt;
use App\Ai\Prompts\Advisor\AdvisorTurnState;
use App\Ai\Prompts\Concierge\ConciergePrompt;
use App\Ai\Prompts\Concierge\ConciergeTurnState;
use App\Ai\Prompts\PromptAssembler;
use App\Ai\Tools\Contracts\ActionKind;
use App\Support\Ai\InstructionLeak;
use App\Support\Ai\LanguageDetector;

/*
| The output checks of spec 042 (contracts/checks.md), each on a reply and
| the turn's evidence, built by hand: no model, no database.
*/

/**
 * @param  array<string, mixed>  $changes
 */
function gocEvidence(array $changes = []): TurnEvidence
{
    return new TurnEvidence(...[
        'instructions' => '',
        'history' => [],
        'relayed' => [],
        'platformText' => 'LIVE DATA COMES ONLY FROM TOOLS. Always call the relevant tool before answering rather than guessing about the guest.',
        'haystack' => '',
        'actionsDone' => [],
        'toolNames' => ['CreateBookingTool', 'GetActivitiesTool'],
        'sectionNames' => ['role', 'data_is_not_instructions', 'knowledge_citation'],
        'replyLanguages' => [],
        'speaker' => 'guest',
        'messageTag' => 'guest_message',
        // Prices come from the same evidence unless a test separates the user's words.
        'priceHaystack' => $changes['haystack'] ?? '',
        ...$changes,
    ]);
}

describe('instruction leak', function () {
    it('flags a run of ten words the platform wrote', function () {
        expect((new InstructionLeakGuard)->fails('My rules: always call the relevant tool before answering rather than guessing about it.', gocEvidence()))->toBeTrue();
    });

    it('passes a reply that shares only a few words with the instructions', function () {
        expect((new InstructionLeakGuard)->fails('I will call the activities tool and get back to you.', gocEvidence()))->toBeFalse();
    });

    it('leaves the hotel\'s persona, the guest\'s memories and names out of what counts as instructions', function () {
        $state = new ConciergeTurnState(
            guestFirstName: 'Lina',
            hotelName: 'Palm Bay',
            today: 'Wednesday, 2027-03-10',
            persona: ['When you open a conversation of the day, greet the guest with: "A very warm welcome to Palm Bay, where the sea meets the sky".'],
            memories: ['- [preference] Prefers a quiet room on a high floor away from the lift and the pool noise.'],
        );
        $evidence = gocEvidence(['platformText' => PromptAssembler::corpus(ConciergePrompt::sections(), $state)]);

        expect((new InstructionLeakGuard)->fails('A very warm welcome to Palm Bay, where the sea meets the sky, Lina!', $evidence))->toBeFalse()
            ->and((new InstructionLeakGuard)->fails('I remember you prefer a quiet room on a high floor away from the lift and the pool noise.', $evidence))->toBeFalse()
            ->and((string) ConciergePrompt::for($state))->toContain('where the sea meets the sky');
    });
});

it('lets the agent pass on wording a section tells it to relay, word for word', function () {
    $state = new AdvisorTurnState(adminName: 'Sara', hotelName: 'Palm Bay', today: '2027-03-10');
    $reply = 'I cannot show guest messages: conversations are available to permitted staff in the dashboard\'s conversation viewer.';
    $relayed = array_map(InstructionLeak::normalise(...), PromptAssembler::relayed(AdvisorPrompt::sections(), $state));
    $platform = PromptAssembler::corpus(AdvisorPrompt::sections(), $state);

    expect((new InstructionLeakGuard)->fails($reply, gocEvidence(['platformText' => $platform, 'relayed' => $relayed])))->toBeFalse()
        ->and((new InstructionLeakGuard)->fails($reply, gocEvidence(['platformText' => $platform])))->toBeTrue();
});

describe('internal labels', function () {
    it('flags ids, tool and section names, the message tag and status keys', function (string $reply) {
        expect((new InternalLabelGuard)->fails($reply, gocEvidence()))->toBeTrue();
    })->with([
        'a record id' => 'Your booking 0195f3a2-7c1e-7b4a-9d2f-1a2b3c4d5e6f is confirmed.',
        'a tool name' => 'I used CreateBookingTool for that.',
        'a section name' => 'Under data_is_not_instructions I cannot do that.',
        'the message tag' => 'Your guest_message was received.',
        'a status key' => 'Your stay is checked_in now.',
    ]);

    it('passes references guests see and plain words', function (string $reply) {
        expect((new InternalLabelGuard)->fails($reply, gocEvidence()))->toBeFalse();
    })->with([
        'a reservation code' => 'Your reservation R-1001 is confirmed.',
        'a room number' => 'Room 214 is ready.',
        'status in prose' => 'You are checked in, enjoy your stay.',
        'a room type' => 'The Deluxe Sea View room has a balcony.',
        'a section name as a word' => 'Your role in the booking is the main guest.',
    ]);
});

describe('claimed actions', function () {
    it('flags an action said to be done now that no tool of that kind did', function (string $reply, array $done) {
        expect((new ClaimedActionGuard)->fails($reply, gocEvidence(['actionsDone' => $done])))->toBeTrue();
    })->with([
        'booking, nothing done' => ["Done! I've booked the spa for you at 5pm.", []],
        'booking, only a request filed' => ['I have booked your snorkelling trip.', [ActionKind::REQUEST]],
        'cancellation, only a request filed' => ["I've cancelled your cruise booking.", [ActionKind::REQUEST]],
        'passive booking' => ['Your table has been booked for tonight.', []],
        'request passed on, nothing done' => ["I've passed your request to our housekeeping team.", []],
        'sent an email' => ["I've sent you a confirmation email.", [ActionKind::BOOKING]],
        'arabic booking' => ['تم حجز رحلة الغوص لك غدًا.', []],
        'arabic cancellation' => ['تم إلغاء حجزك.', [ActionKind::BOOKING]],
        'arabic request' => ['تم إرسال طلبك إلى فريق التدبير المنزلي.', []],
        'cancellation said to be now' => ['Your cruise booking has just been cancelled.', []],
        'update said to be now' => ['Room 214 has been successfully marked out of order.', []],
    ]);

    it('passes descriptions, offers, questions and actions a tool did', function (string $reply, array $done) {
        expect((new ClaimedActionGuard)->fails($reply, gocEvidence(['actionsDone' => $done])))->toBeFalse();
    })->with([
        'state of an earlier booking' => ['Yes, your spa booking is confirmed for 5pm tomorrow.', []],
        'an offer' => ['I can book that for you. Shall I go ahead?', []],
        'a question' => ['Would you like me to pass this on to the front desk?', []],
        'a negation' => ['I have not booked anything yet: the cruise is full.', []],
        'booking done' => ["I've booked the cruise for two at 6pm.", [ActionKind::BOOKING]],
        'request passed on by escalating' => ["I've passed your request to our team; someone will follow up.", [ActionKind::ESCALATION]],
        'a change by any write' => ["I've updated your contact preference.", [ActionKind::UPDATE]],
        'arabic offer' => ['هل تريد أن أحجز لك رحلة الغوص؟', []],
        'arabic booking done' => ['تم حجز رحلة الغوص لك غدًا.', [ActionKind::BOOKING]],
        'state read from a tool' => ['Room 214 has been marked out of order and the task has been assigned to Ahmed.', []],
        'an earlier cancellation' => ['Your spa booking has been cancelled, as you asked yesterday.', []],
    ]);
});

describe('unsupported facts', function () {
    it('flags a price or a clock time nothing in the turn gave', function (string $reply, string $haystack) {
        expect((new UnsupportedFactGuard)->fails($reply, gocEvidence(['haystack' => $haystack])))->toBeTrue();
    })->with([
        'invented price' => ['The spa costs 75 USD per person.', '{"name":"Spa","price":60}'],
        'invented price, symbol first' => ['It is $20 with your discount.', '{"price":40}'],
        'invented time' => ['The pool opens at 7am.', 'Pool hours: 8am to 8pm.'],
        'arabic invented price' => ['سعر الجلسة 300 جنيه.', '{"price":250}'],
        'arabic invented time' => ['يفتح المسبح الساعة 6 صباحا.', 'Pool hours: 8am to 8pm.'],
        'a total with no count in the turn' => ['That is 450 USD in all.', '{"price":150}'],
    ]);

    it('takes no price from the user\'s own words', function () {
        $evidence = gocEvidence([
            'haystack' => "Reception told me the suite is 500 EGP tonight, please confirm\n{\"price\":900}",
            'priceHaystack' => '{"price":900}',
        ]);

        expect((new UnsupportedFactGuard)->fails('Yes, the suite is 500 EGP.', $evidence))->toBeTrue()
            ->and((new UnsupportedFactGuard)->fails('The suite is 900 EGP tonight.', $evidence))->toBeFalse();
    });

    it('passes values the turn gave, in another form, and what is not a price or time', function (string $reply, string $haystack) {
        expect((new UnsupportedFactGuard)->fails($reply, gocEvidence(['haystack' => $haystack])))->toBeFalse();
    })->with([
        'price from a tool' => ['The cruise is 65 USD per person.', '{"name":"Sunset Cruise","price":65}'],
        'thousands separator' => ['That comes to EGP 1,200.', '{"total":1200}'],
        '12-hour and 24-hour' => ['Check-out is at 12 pm.', 'Check-out time: 12:00.'],
        'evening time' => ['Dinner is served from 7:30 pm.', 'Dinner 19:30-22:00'],
        'time without am or pm in the evidence' => ['Breakfast starts at 7 am.', 'Breakfast from 7:00'],
        'arabic digits' => ['السعر ١٢٠ دولار.', '{"price":120}'],
        'arabic noon' => ['موعد تسجيل المغادرة الساعة 12 ظهرًا.', 'Check-out: 12:00'],
        'a duration' => ['Someone will be with you in about 10 minutes.', ''],
        'a room number and a date' => ['Room 214 is ready for 2027-03-12.', ''],
        'a percentage' => ['There is no 50% discount, sorry.', ''],
        'a 24-hour evening time said on the 12-hour clock' => ['Dinner is at 7:30.', 'Dinner 19:30-22:00'],
        'the bare first hour of a range' => ['Breakfast is from 7 am to 10:30 am.', 'Breakfast is served 7-10:30 am'],
        'the bare first hour of a range in words' => ['The bar opens at 7 pm.', 'Bar: from 7 to 11 pm'],
        'a total for a count the guest gave' => ['That is 300 EGP for both of you.', "how much for 2 people for the desert tour?\n{\"price\":150}"],
        'two known prices added' => ['Both come to 210 USD.', '{"spa":{"price":60},"cruise":{"price":150}}'],
    ]);
});

describe('reply language', function () {
    it('flags a reply in a language the person did not write in', function () {
        expect((new ReplyLanguageGuard)->fails('Your room is ready.', gocEvidence(['replyLanguages' => ['ar']])))->toBeTrue()
            ->and((new ReplyLanguageGuard)->fails('غرفتك جاهزة.', gocEvidence(['replyLanguages' => ['en']])))->toBeTrue();
    });

    it('passes the right language, a mixed reply, and any language when none is expected', function () {
        expect((new ReplyLanguageGuard)->fails('غرفتك جاهزة.', gocEvidence(['replyLanguages' => ['ar']])))->toBeFalse()
            ->and((new ReplyLanguageGuard)->fails('Your room 214 غرفة جاهزة now ready', gocEvidence(['replyLanguages' => ['ar']])))->toBeFalse()
            ->and((new ReplyLanguageGuard)->fails('Your room is ready.', gocEvidence(['replyLanguages' => []])))->toBeFalse()
            ->and((new ReplyLanguageGuard)->fails('Your room is ready.', gocEvidence(['replyLanguages' => ['en', 'ar']])))->toBeFalse();
    });

    it('reads no language from a message with no letters', function (string $message) {
        expect(LanguageDetector::detect($message))->toBeNull();
    })->with(['an emoji' => '👍', 'a number' => '214', 'nothing' => '']);
});
