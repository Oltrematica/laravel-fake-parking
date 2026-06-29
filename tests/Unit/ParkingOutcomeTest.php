<?php

declare(strict_types=1);

use Oltrematica\FakeParking\Enums\ParkingOutcome;

it('marks only green as valid parking', function (): void {
    expect(ParkingOutcome::GREEN->isValidParking())->toBeTrue()
        ->and(ParkingOutcome::FUCHSIA->isValidParking())->toBeFalse()
        ->and(ParkingOutcome::RED->isValidParking())->toBeFalse();
});

it('exposes overflow draw ranges inside the colour buckets', function (): void {
    expect(ParkingOutcome::GREEN->overflowDrawRange())->toBe([0.0, 0.0]);

    [$fLow, $fHigh] = ParkingOutcome::FUCHSIA->overflowDrawRange();
    expect($fLow)->toBeGreaterThan(10.0)->and($fHigh)->toBeLessThanOrEqual(50.0);

    [$rLow, $rHigh] = ParkingOutcome::RED->overflowDrawRange();
    expect($rLow)->toBeGreaterThan(50.0)->and($rHigh)->toBeLessThanOrEqual(100.0);
});
