<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Support;

use Oltrematica\FakeParking\Enums\ParkingOutcome;

class OutcomeDecision
{
    public function __construct(
        public readonly ParkingOutcome $outcome,
        public readonly int $durationMinutes,
        public readonly float $overflowPercent,
    ) {}
}
