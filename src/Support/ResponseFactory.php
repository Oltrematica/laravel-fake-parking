<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Support;

use Carbon\CarbonInterface;
use Oltrematica\ParkingHub\DTOs\ParkingValidationResponseData;
use Oltrematica\ParkingHub\DTOs\PurchasedParkingData;
use Oltrematica\ParkingHub\Enums\ProviderInteractionStatus;

class ResponseFactory
{
    public function build(
        OutcomeDecision $decision,
        string $plate,
        CarbonInterface $verificationTimestamp,
        CarbonInterface $requestTimestamp,
    ): ParkingValidationResponseData {
        $duration = $decision->durationMinutes;

        if ($decision->outcome->isValidParking()) {
            $start = $verificationTimestamp->copy()->subMinutes((int) floor($duration / 2));
            $end = $start->copy()->addMinutes($duration);
            $isValid = true;
        } else {
            $overflowMinutes = max(1, (int) round($duration * $decision->overflowPercent / 100));
            $end = $verificationTimestamp->copy()->subMinutes($overflowMinutes);
            $start = $end->copy()->subMinutes($duration);
            $isValid = false;
        }

        return new ParkingValidationResponseData(
            responseStatus: ProviderInteractionStatus::SUCCESS_OK,
            plate: $plate,
            requestTimestamp: $requestTimestamp,
            verificationTimestamp: $verificationTimestamp,
            isValid: $isValid,
            parkingEndTime: $end,
            purchasedParkings: [
                new PurchasedParkingData(startDateTime: $start, endDateTime: $end),
            ],
        );
    }
}
