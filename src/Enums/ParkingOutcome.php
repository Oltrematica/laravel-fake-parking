<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Enums;

enum ParkingOutcome: string
{
    case GREEN = 'green';
    case FUCHSIA = 'fuchsia';
    case RED = 'red';

    public function isValidParking(): bool
    {
        return $this === self::GREEN;
    }

    /**
     * Inclusive [low, high] percentage range from which the overflow% is drawn.
     * Margins keep the resulting minute-ratio safely inside the colour bucket
     * after integer rounding.
     *
     * @return array{float, float}
     */
    public function overflowDrawRange(): array
    {
        return match ($this) {
            self::GREEN => [0.0, 0.0],
            self::FUCHSIA => [20.0, 45.0],
            self::RED => [60.0, 90.0],
        };
    }
}
