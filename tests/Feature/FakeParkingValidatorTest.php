<?php

declare(strict_types=1);

use Carbon\Carbon;
use Oltrematica\FakeParking\Support\FakeParkingValidator;
use Oltrematica\ParkingHub\Contracts\ParkingValidator;
use Oltrematica\ParkingHub\Enums\ProviderInteractionStatus;

it('implements the ParkingValidator contract', function (): void {
    expect(new FakeParkingValidator)->toBeInstanceOf(ParkingValidator::class);
});

it('works with an empty config using built-in defaults', function (): void {
    $dto = (new FakeParkingValidator)->checkPlate('AA123BB', Carbon::parse('2026-06-29 12:00:00'));

    expect($dto->responseStatus)->toBe(ProviderInteractionStatus::SUCCESS_OK)
        ->and($dto->plate)->toBe('AA123BB')
        ->and($dto->purchasedParkings)->toHaveCount(1);
});

it('defaults verification timestamp to now when null', function (): void {
    Carbon::setTestNow('2026-06-29 09:30:00');
    $dto = (new FakeParkingValidator)->checkPlate('AA123BB', null);

    expect($dto->verificationTimestamp->toDateTimeString())->toBe('2026-06-29 09:30:00');
    Carbon::setTestNow();
});

it('is deterministic across instances for the same plate', function (): void {
    $verif = Carbon::parse('2026-06-29 12:00:00');
    $a = (new FakeParkingValidator)->checkPlate('ZZ999ZZ', $verif);
    $b = (new FakeParkingValidator)->checkPlate('ZZ999ZZ', $verif);

    expect($b->isValid)->toBe($a->isValid)
        ->and($b->parkingEndTime?->toDateTimeString())->toBe($a->parkingEndTime?->toDateTimeString());
});

it('rejects probabilities that sum to zero', function (): void {
    new FakeParkingValidator(['probabilities' => ['green' => 0, 'red' => 0, 'fuchsia' => 0]]);
})->throws(InvalidArgumentException::class);

it('rejects a duration range with min greater than max', function (): void {
    new FakeParkingValidator(['duration' => ['min' => 200, 'max' => 30]]);
})->throws(InvalidArgumentException::class);

it('rejects negative probability weights', function (): void {
    new FakeParkingValidator(['probabilities' => ['green' => -1, 'red' => 20, 'fuchsia' => 3]]);
})->throws(InvalidArgumentException::class);
