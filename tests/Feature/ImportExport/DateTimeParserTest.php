<?php

use App\Enums\ImportDateOrder;
use App\Support\Import\DateTimeParser;

it('reads a moment in hotel time, or refuses it', function (mixed $raw, ?string $utc, ImportDateOrder $order = ImportDateOrder::DAY_FIRST) {
    expect(DateTimeParser::parse($raw, $order, 'Asia/Riyadh')?->utc()->toDateTimeString())->toBe($utc);
})->with([
    ['2026-12-25 14:30', '2026-12-25 11:30:00'],
    ['2026-12-25T14:30:05', '2026-12-25 11:30:05'],
    ['25/12/2026 2:30 PM', '2026-12-25 11:30:00'],
    ['12/25/2026 2:30pm', '2026-12-25 11:30:00', ImportDateOrder::MONTH_FIRST],
    ['25 Dec 2026 12:05 a.m.', '2026-12-24 21:05:00'],
    ['٢٠٢٦-١٢-٢٥ ١٤:٣٠', '2026-12-25 11:30:00'],
    [46381.5, '2026-12-25 09:00:00'],
    [46381, null],
    ['2026-12-25', null],
    ['12/25/2026 14:30', null],
    ['2026-12-25 24:30', null],
    ['2026-12-25 13:30 PM', null],
    ['2026-02-31 14:30', null],
    ['', null],
    [null, null],
]);

it('reads a date and a time from two cells', function (mixed $date, mixed $time, ?string $utc) {
    expect(DateTimeParser::combine($date, $time, ImportDateOrder::DAY_FIRST, 'UTC')?->toDateTimeString())->toBe($utc);
})->with([
    ['25/12/2026', '14:30', '2026-12-25 14:30:00'],
    [46381, 0.5, '2026-12-25 12:00:00'],
    ['2026-12-25', null, null],
    [null, '14:30', null],
]);
