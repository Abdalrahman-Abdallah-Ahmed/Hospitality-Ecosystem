<?php

use App\Support\Import\AmountParser;

it('reads a money amount only as the number written', function (mixed $raw, ?string $expected) {
    expect(AmountParser::money($raw))->toBe($expected);
})->with([
    'plain' => ['1200.50', '1200.50'],
    'grouped' => ['1,200.50', '1200.50'],
    'grouped without decimals' => ['1,200', '1200.00'],
    'arabic digits' => ['١٢٠٠', '1200.00'],
    'spaces around' => [' 40 ', '40.00'],
    'number cell' => [1200.5, '1200.50'],
    'european' => ['1.200,50', null],
    'comma decimal' => ['12,50', null],
    'currency text' => ['EGP 500', null],
    'bad grouping' => ['1,20', null],
    'three decimals' => ['1.234', null],
    'three decimals in a cell' => [1.234, null],
    'zero' => ['0', null],
    'negative' => ['-5', null],
    'blank' => ['', null],
    'words' => ['abc', null],
    'too large' => ['10000000000', null],
]);
