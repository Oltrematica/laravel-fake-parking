<?php

declare(strict_types=1);

use Carbon\Carbon;
use Oltrematica\FakeParking\Enums\ParkingOutcome;
use Oltrematica\FakeParking\Support\OutcomeDecision;
use Oltrematica\FakeParking\Support\ResponseFactory;
use Oltrematica\ParkingHub\DTOs\ParkingValidationResponseData;
use Oltrematica\ParkingHub\Enums\ProviderInteractionStatus;

function overflowPercentOf(ParkingValidationResponseData $dto, Carbon $at): float
{
    $range = $dto->findClosestParkingRange($at);
    if ($range['duration_minutes'] === null || $range['duration_minutes'] === 0) {
        return 0.0;
    }

    return ($range['overflow_minutes'] / $range['duration_minutes']) * 100;
}

it('builds a currently-valid parking for green (overflow <= 10%)', function (): void {
    $verif = Carbon::parse('2026-06-29 12:00:00');
    $dto = (new ResponseFactory)->build(
        new OutcomeDecision(ParkingOutcome::GREEN, 120, 0.0),
        'AA123BB',
        $verif,
        $verif,
    );

    expect($dto->responseStatus)->toBe(ProviderInteractionStatus::SUCCESS_OK)
        ->and($dto->isValid)->toBeTrue()
        ->and($dto->purchasedParkings)->toHaveCount(1)
        ->and(overflowPercentOf($dto, $verif))->toBeLessThanOrEqual(10.0);
});

it('builds an expired parking in the fuchsia bucket (10% < overflow <= 50%)', function (): void {
    $verif = Carbon::parse('2026-06-29 12:00:00');
    $dto = (new ResponseFactory)->build(
        new OutcomeDecision(ParkingOutcome::FUCHSIA, 120, 30.0),
        'AA123BB',
        $verif,
        $verif,
    );

    $overflow = overflowPercentOf($dto, $verif);
    expect($dto->isValid)->toBeFalse()
        ->and($overflow)->toBeGreaterThan(10.0)
        ->and($overflow)->toBeLessThanOrEqual(50.0);
});

it('builds an expired parking in the red bucket (overflow > 50%)', function (): void {
    $verif = Carbon::parse('2026-06-29 12:00:00');
    $dto = (new ResponseFactory)->build(
        new OutcomeDecision(ParkingOutcome::RED, 120, 75.0),
        'AA123BB',
        $verif,
        $verif,
    );

    expect($dto->isValid)->toBeFalse()
        ->and(overflowPercentOf($dto, $verif))->toBeGreaterThan(50.0);
});
