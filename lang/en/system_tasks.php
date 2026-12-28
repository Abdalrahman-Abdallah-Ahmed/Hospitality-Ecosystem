<?php

/*
| What the system writes on records the whole team reads (spec 053, FR-030):
| task titles and descriptions, a booking's cancellation reason, a payment's
| item. Written once, in the hotel's default language (Locale::forHotel()), and
| never rewritten when that changes.
*/

return [
    'cleaning' => [
        'check_out' => 'Clean room :room after check-out',
        'stay_over' => 'Stay-over clean room :room',
        're_clean' => 'Re-clean room :room',
        'return_to_service' => 'Clean room :room after repair',
        'manual' => 'Clean room :room',
    ],

    'inspection' => 'Inspect room :room',
    'failed_inspection' => 'Failed inspection: :note',

    'maintenance' => 'Room :room: :issue',

    'cancellation_request' => 'Cancellation request: :item on :date (:reference)',
    'no_date' => 'no date',
    'cancelled_on_request' => "Cancelled at the guest's request.",

    'escalation' => 'Guest needs human assistance',
    'no_credits' => 'The account is out of AI credits, so the concierge could not answer. The guest wrote: :message',
    'daily_cap' => 'The hotel reached its daily AI message limit, so the concierge did not answer. The guest wrote: :message',
    'credit_limit' => 'The hotel used its monthly AI credit limit, so the concierge did not answer. The guest wrote: :message',

    'unanswered' => "The concierge could not answer the guest's last message; please follow up.",

    // Task::memoryRequest() recognises saved titles by these words: do not reword them.
    'memory_request' => [
        'forget_memory' => 'Memory request — forget',
        'see_memories' => 'Memory request — see memories',
    ],

    'room_change' => 'Room change request',
    'room_change_from' => 'Room change request (room :room)',
    'room_preference' => 'Preference: :preference',

    'booking_ended' => [
        'reservation_cancelled' => 'Reservation :code was cancelled.',
        'reservation_no_show' => 'Reservation :code was marked as a no-show.',
        'early_check_out' => 'The guest of reservation :code checked out early.',
        'reservation_deleted' => 'Reservation :code was deleted.',
    ],

    'reservation_payment' => 'Reservation :code',

    'room_type_description' => 'Created automatically; review capacity and price.',

    'imported_cancelled' => 'Imported with a cancelled or no-show reservation.',
];
