<?php

use App\Support\Money;

it('converts major amounts to minor units without floating point drift', function (string|int|float $input, int $expected) {
    expect(Money::toMinor($input))->toBe($expected);
})->with([
    ['0.01', 1],
    ['19.99', 1999],
    ['100.5', 10050],
    ['100.50', 10050],
    [100, 10000],
    [19.99, 1999],
]);

it('formats minor units back to two-decimal major strings', function (int $minor, string $expected) {
    expect(Money::toMajor($minor))->toBe($expected);
})->with([
    [0, '0.00'],
    [1, '0.01'],
    [50, '0.50'],
    [1999, '19.99'],
    [100000, '1000.00'],
]);

it('rejects negative or more than two decimal places', function (string $invalid) {
    expect(fn () => Money::toMinor($invalid))->toThrow(InvalidArgumentException::class);
})->with([
    ['-10.00'],
    ['10.123'],
    ['abc'],
]);
