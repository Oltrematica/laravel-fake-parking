<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Support;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;
use Oltrematica\ParkingHub\Contracts\ParkingValidator;
use Oltrematica\ParkingHub\DTOs\ParkingValidationResponseData;

class FakeParkingValidator implements ParkingValidator
{
    /** @var array{green:int,red:int,fuchsia:int} */
    private array $weights;

    private bool $deterministic;

    /** @var array{min:int,max:int} */
    private array $durationRange;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config = [])
    {
        /** @var array<string, mixed> $probabilities */
        $probabilities = is_array($config['probabilities'] ?? null) ? $config['probabilities'] : [];
        $this->weights = [
            'green' => $this->intOption($probabilities, 'green', 65),
            'red' => $this->intOption($probabilities, 'red', 20),
            'fuchsia' => $this->intOption($probabilities, 'fuchsia', 3),
        ];

        if (array_sum($this->weights) <= 0) {
            throw new InvalidArgumentException('Fake parking probabilities must sum to a positive value.');
        }

        $this->deterministic = (bool) ($config['deterministic'] ?? true);

        /** @var array<string, mixed> $duration */
        $duration = is_array($config['duration'] ?? null) ? $config['duration'] : [];
        $min = $this->intOption($duration, 'min', 30);
        $max = $this->intOption($duration, 'max', 180);

        if ($min < 1 || $max < $min) {
            throw new InvalidArgumentException('Fake parking duration must satisfy 1 <= min <= max.');
        }

        $this->durationRange = ['min' => $min, 'max' => $max];
    }

    public function checkPlate(
        string $plateNumber,
        ?CarbonInterface $verificationDateTime
    ): ParkingValidationResponseData {
        $requestTimestamp = Carbon::now();
        $verificationTimestamp = $verificationDateTime ?? Carbon::now();

        $decision = (new OutcomeSelector($this->weights, $this->deterministic, $this->durationRange))
            ->select($plateNumber);

        return (new ResponseFactory)->build(
            $decision,
            $plateNumber,
            $verificationTimestamp,
            $requestTimestamp,
        );
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function intOption(array $source, string $key, int $default): int
    {
        $value = $source[$key] ?? $default;

        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("Fake parking option [{$key}] must be a non-negative integer.");
        }

        return $value;
    }
}
