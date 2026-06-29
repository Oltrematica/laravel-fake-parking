<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Support;

use Oltrematica\FakeParking\Enums\ParkingOutcome;

class OutcomeSelector
{
    /**
     * @param  array{green:int,red:int,fuchsia:int}  $weights
     * @param  array{min:int,max:int}  $durationRange
     */
    public function __construct(
        private readonly array $weights,
        private readonly bool $deterministic,
        private readonly array $durationRange,
    ) {}

    public function select(string $plate): OutcomeDecision
    {
        $normalized = strtoupper(trim($plate));

        [$bucketDraw, $durationDraw, $overflowDraw] = $this->draws($normalized);

        $outcome = $this->pickOutcome($bucketDraw);
        $duration = $this->pickDuration($durationDraw);
        $overflow = $this->pickOverflow($outcome, $overflowDraw);

        return new OutcomeDecision($outcome, $duration, $overflow);
    }

    /**
     * Three independent pseudo-random unit floats in [0, 1).
     *
     * @return array{float, float, float}
     */
    private function draws(string $normalized): array
    {
        if (! $this->deterministic) {
            return [$this->randomUnit(), $this->randomUnit(), $this->randomUnit()];
        }

        $hash = md5($normalized);
        $max = (float) 0xFFFFFFFF;

        return [
            (float) hexdec(substr($hash, 0, 8)) / $max,
            (float) hexdec(substr($hash, 8, 8)) / $max,
            (float) hexdec(substr($hash, 16, 8)) / $max,
        ];
    }

    private function randomUnit(): float
    {
        return random_int(0, PHP_INT_MAX - 1) / PHP_INT_MAX;
    }

    private function pickOutcome(float $draw): ParkingOutcome
    {
        $green = $this->weights['green'];
        $red = $this->weights['red'];
        $fuchsia = $this->weights['fuchsia'];
        $total = $green + $red + $fuchsia;

        $point = $draw * $total;

        if ($point < $green) {
            return ParkingOutcome::GREEN;
        }

        if ($point < $green + $red) {
            return ParkingOutcome::RED;
        }

        return ParkingOutcome::FUCHSIA;
    }

    private function pickDuration(float $draw): int
    {
        $min = $this->durationRange['min'];
        $max = $this->durationRange['max'];

        return $min + (int) round($draw * ($max - $min));
    }

    private function pickOverflow(ParkingOutcome $outcome, float $draw): float
    {
        [$low, $high] = $outcome->overflowDrawRange();

        return $low + $draw * ($high - $low);
    }
}
