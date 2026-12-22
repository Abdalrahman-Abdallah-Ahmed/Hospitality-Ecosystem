<?php

/*
 * Fixed messages telling a guest what happened to their activity booking
 * (spec 048), by WhatsApp and email. Never AI-written, and never carrying the
 * internal cancellation reason or a staff name. A note staff wrote for the
 * guest follows on its own line.
 */
return [

    'confirmed' => 'Hello :first_name, your booking at :hotel is confirmed: :booking.',

    'declined' => 'Hello :first_name, we are sorry, :hotel could not confirm your booking: :booking.',

    'moved' => 'Hello :first_name, your booking at :hotel has changed. It is now: :booking.',

    'cancelled' => 'Hello :first_name, your booking at :hotel has been cancelled: :booking.',

    'cancelled_on_request' => 'Hello :first_name, your booking at :hotel has been cancelled as you asked: :booking.',

    'reservation_ended' => 'Hello :first_name, because your reservation at :hotel has ended, these activity bookings have been cancelled:',

    'cancellation_declined' => 'Hello :first_name, your booking at :hotel is still in place: :booking.',

    'still_waiting' => 'It is not confirmed yet. We will let you know.',

    'subjects' => [
        'confirmed' => ':hotel: your booking :reference is confirmed',
        'declined' => ':hotel: your booking :reference could not be confirmed',
        'moved' => ':hotel: your booking :reference has changed',
        'cancelled' => ':hotel: your booking :reference is cancelled',
        'cancelled_on_request' => ':hotel: your booking :reference is cancelled',
        'reservation_ended' => ':hotel: your activity bookings are cancelled',
        'cancellation_declined' => ':hotel: your booking :reference is still in place',
    ],

    'on_date' => 'on :date',
    'at_time' => 'at :time',
    'reference' => '(ref. :reference)',

    // When the guest's first name is not known.
    'guest' => 'there',

];
