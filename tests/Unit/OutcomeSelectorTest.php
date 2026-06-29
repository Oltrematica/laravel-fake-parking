<?php

declare(strict_types=1);

use Oltrematica\FakeParking\Enums\ParkingOutcome;
use Oltrematica\FakeParking\Support\OutcomeSelector;

/**
 * @param  array{green:int,red:int,fuchsia:int}  $weights
 */
function makeSelector(array $weights = ['green' => 65, 'red' => 20, 'fuchsia' => 3]): OutcomeSelector
{
    return new OutcomeSelector($weights, true, ['min' => 30, 'max' => 180]);
}

it('is deterministic for the same plate', function (): void {
    $selector = makeSelector();
    $first = $selector->select('AA123BB');
    $second = $selector->select('AA123BB');

    expect($second->outcome)->toBe($first->outcome)
        ->and($second->durationMinutes)->toBe($first->durationMinutes)
        ->and($second->overflowPercent)->toBe($first->overflowPercent);
});

it('normalises the plate before seeding', function (): void {
    $selector = makeSelector();
    expect($selector->select('  aa123bb ')->outcome)->toBe($selector->select('AA123BB')->outcome);
});

it('keeps duration within the configured range', function (): void {
    $selector = makeSelector();
    foreach (['AB111CD', 'ZZ999ZZ', 'GG456HH', 'KK000LL'] as $plate) {
        $decision = $selector->select($plate);
        expect($decision->durationMinutes)->toBeGreaterThanOrEqual(30)
            ->and($decision->durationMinutes)->toBeLessThanOrEqual(180);
    }
});

it('draws overflow inside the bucket range for the outcome', function (): void {
    $selector = makeSelector();
    foreach (range(1, 200) as $i) {
        $decision = $selector->select("PLATE{$i}");
        [$low, $high] = $decision->outcome->overflowDrawRange();
        expect($decision->overflowPercent)->toBeGreaterThanOrEqual($low)
            ->and($decision->overflowPercent)->toBeLessThanOrEqual($high);
    }
});

it('approximates the configured distribution over many plates', function (): void {
    $selector = makeSelector(['green' => 65, 'red' => 20, 'fuchsia' => 3]);
    $counts = [ParkingOutcome::GREEN->value => 0, ParkingOutcome::RED->value => 0, ParkingOutcome::FUCHSIA->value => 0];

    $n = 10000;
    foreach (range(1, $n) as $i) {
        $counts[$selector->select("SEED-{$i}")->outcome->value]++;
    }

    // expected normalised shares: green ~0.739, red ~0.227, fuchsia ~0.034
    expect($counts[ParkingOutcome::GREEN->value] / $n)->toBeGreaterThan(0.69)->toBeLessThan(0.79)
        ->and($counts[ParkingOutcome::RED->value] / $n)->toBeGreaterThan(0.18)->toBeLessThan(0.27)
        ->and($counts[ParkingOutcome::FUCHSIA->value] / $n)->toBeGreaterThan(0.01)->toBeLessThan(0.07);
});
