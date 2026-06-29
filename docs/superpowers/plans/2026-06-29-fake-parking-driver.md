# Fake Parking Driver Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Costruire `oltrematica/laravel-fake-parking`, un driver di parcheggio fake per `oltrematica/laravel-parking-hub` che, letta una targa, restituisce un esito stabile-per-targa mappabile a verde/fucsia/rosso con probabilità configurabili.

**Architecture:** Pacchetto Laravel standalone con auto-discovery. `FakeParkingValidator` implementa il contratto `ParkingValidator` e delega a `OutcomeSelector` (scelta pseudo-casuale deterministica del bucket + durata + overflow%) e `ResponseFactory` (costruzione pura del DTO `ParkingValidationResponseData` con un `PurchasedParkingData` calibrato sull'overflow voluto).

**Tech Stack:** PHP 8.3+, illuminate/contracts, oltrematica/laravel-parking-hub (contratto + DTO + enum, trascina spatie/laravel-data), Pest + Orchestra Testbench, Larastan, Pint, Rector.

## Global Constraints

- PHP `^8.3`; `declare(strict_types=1)` in ogni file PHP.
- Namespace PSR-4: `Oltrematica\FakeParking\` → `src/`.
- Package name: `oltrematica/laravel-fake-parking`; driver key: `fake`.
- Provider auto-discovery: `Oltrematica\FakeParking\FakeParkingServiceProvider`.
- Tutte le risposte usano `ProviderInteractionStatus::SUCCESS_OK` e contengono esattamente 1 `PurchasedParkingData`.
- Verde ⇒ `isValid = true` (parcheggio valido ora, overflow 0%); Fucsia/Rosso ⇒ `isValid = false` (parcheggio scaduto).
- Pesi default: green 65, red 20, fuchsia 3 (normalizzati a 100% via somma). Determinismo default: true. Durata default: 30–180 min.
- Nessun esito whitelist; nessuna simulazione di errori provider.
- Bucket overflow: Verde 0% (≤10%); Fucsia draw in [20,45]; Rosso draw in [60,90] (margini di sicurezza interni a (10,50] e (50,100] per resistere all'arrotondamento dei minuti).

---

### Task 1: Scaffold del pacchetto (composer, config, service provider, tooling)

**Files:**
- Create: `composer.json`
- Create: `config/fake-parking.php`
- Create: `src/FakeParkingServiceProvider.php`
- Create: `pint.json`, `phpstan.neon.dist`, `rector.php`, `phpunit.xml.dist`
- Create: `tests/Pest.php`, `tests/TestCase.php`, `tests/UnitTestCase.php`, `tests/ArchTest.php`
- Create: `.gitignore`

**Interfaces:**
- Produces: pacchetto installabile; config key `fake-parking`; provider che fa merge+publish del config; basi di test `TestCase` (con provider) e `UnitTestCase` (senza).

- [ ] **Step 1: `composer.json`**

```json
{
    "name": "oltrematica/laravel-fake-parking",
    "description": "Fake parking driver for oltrematica/laravel-parking-hub: returns random-but-stable parking outcomes for demo environments without any external API.",
    "type": "library",
    "keywords": ["oltrematica", "parking", "fake", "demo", "laravel"],
    "require": {
        "php": "^8.3",
        "illuminate/contracts": "^10.0|^11.0|^12.0|^13.0",
        "oltrematica/laravel-parking-hub": "*"
    },
    "require-dev": {
        "driftingly/rector-laravel": "^2.0",
        "larastan/larastan": "^3.0",
        "laravel/pint": "^1.22",
        "nunomaduro/collision": "^8.8",
        "orchestra/testbench": "^10.3|^11.0",
        "pestphp/pest": "^3.8",
        "pestphp/pest-plugin-arch": "^3.1",
        "pestphp/pest-plugin-laravel": "^3.2",
        "phpstan/extension-installer": "^1.4",
        "phpstan/phpstan-deprecation-rules": "^2.0",
        "phpstan/phpstan-phpunit": "^2.0",
        "rector/rector": "^2.0"
    },
    "repositories": [
        { "type": "path", "url": "../laravel-parking-hub" }
    ],
    "license": "MIT",
    "autoload": {
        "psr-4": { "Oltrematica\\FakeParking\\": "src/" }
    },
    "autoload-dev": {
        "psr-4": { "Oltrematica\\FakeParking\\Tests\\": "tests/" }
    },
    "extra": {
        "laravel": {
            "providers": ["Oltrematica\\FakeParking\\FakeParkingServiceProvider"]
        }
    },
    "authors": [
        { "name": "Mircha Emanuel D'Angelo", "email": "m.dangelo@oltrematica.it", "role": "Maintainer" }
    ],
    "scripts": {
        "post-autoload-dump": "@composer run prepare",
        "prepare": "@php vendor/bin/testbench package:discover --ansi",
        "analyse": "vendor/bin/phpstan analyse --memory-limit=2G",
        "test": "vendor/bin/pest",
        "test-coverage": "vendor/bin/pest --coverage",
        "format": "vendor/bin/pint",
        "refactor": "vendor/bin/rector"
    },
    "config": {
        "sort-packages": true,
        "allow-plugins": {
            "pestphp/pest-plugin": true,
            "phpstan/extension-installer": true
        }
    },
    "minimum-stability": "dev",
    "prefer-stable": true
}
```

- [ ] **Step 2: `config/fake-parking.php`**

```php
<?php

declare(strict_types=1);

return [
    /*
    | Pesi relativi degli esiti. Vengono normalizzati a 100% sulla loro somma.
    */
    'probabilities' => [
        'green' => env('FAKE_PARKING_PROB_GREEN', 65),
        'red' => env('FAKE_PARKING_PROB_RED', 20),
        'fuchsia' => env('FAKE_PARKING_PROB_FUCHSIA', 3),
    ],

    /*
    | true: l'esito è stabile per targa (seed da hash). false: casuale ad ogni lettura.
    */
    'deterministic' => env('FAKE_PARKING_DETERMINISTIC', true),

    /*
    | Durata (minuti) del parcheggio fabbricato.
    */
    'duration' => [
        'min' => env('FAKE_PARKING_DURATION_MIN', 30),
        'max' => env('FAKE_PARKING_DURATION_MAX', 180),
    ],
];
```

- [ ] **Step 3: `src/FakeParkingServiceProvider.php`**

```php
<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking;

use Illuminate\Support\ServiceProvider as LaravelServiceProvider;

class FakeParkingServiceProvider extends LaravelServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/fake-parking.php', 'fake-parking');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/fake-parking.php' => config_path('fake-parking.php'),
            ], 'fake-parking-config');
        }
    }
}
```

- [ ] **Step 4: tooling files**

`pint.json`:
```json
{
    "preset": "laravel",
    "rules": {
        "declare_strict_types": true,
        "final_class": false,
        "fully_qualified_strict_types": true,
        "global_namespace_import": { "import_classes": true, "import_constants": true, "import_functions": true },
        "ordered_class_elements": { "order": ["use_trait", "case", "constant", "property", "construct", "destruct", "magic", "phpunit", "method"] },
        "ordered_interfaces": true,
        "ordered_traits": true,
        "protected_to_private": true,
        "strict_comparison": true
    }
}
```

`phpstan.neon.dist`:
```neon
parameters:
    paths:
        - src/
        - tests/
    level: max
    excludePaths:
        - ./tests/ArchTest.php
        - ./tests/TestCase.php
        - ./tests/UnitTestCase.php
```

`rector.php`:
```php
<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use RectorLaravel\Set\LaravelSetList;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests'])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        earlyReturns: true,
        strictBooleans: true,
    )
    ->withSets([
        LaravelSetList::LARAVEL_CODE_QUALITY,
        LaravelSetList::LARAVEL_COLLECTION,
    ]);
```

`phpunit.xml.dist`:
```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/10.3/phpunit.xsd"
    backupGlobals="false"
    bootstrap="vendor/autoload.php"
    colors="true"
    processIsolation="false"
    stopOnFailure="false"
    executionOrder="random"
    failOnWarning="true"
    failOnRisky="true"
    failOnEmptyTestSuite="true"
    beStrictAboutOutputDuringTests="true"
    cacheDirectory=".phpunit.cache"
    backupStaticProperties="false"
>
    <testsuites>
        <testsuite name="Oltrematica Test Suite">
            <directory>tests</directory>
        </testsuite>
    </testsuites>
    <source>
        <include>
            <directory suffix=".php">./src</directory>
        </include>
    </source>
</phpunit>
```

- [ ] **Step 5: test bootstrap files**

`tests/TestCase.php`:
```php
<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Tests;

use Oltrematica\FakeParking\FakeParkingServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [FakeParkingServiceProvider::class];
    }
}
```

`tests/UnitTestCase.php`:
```php
<?php

declare(strict_types=1);

namespace Oltrematica\FakeParking\Tests;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

class UnitTestCase extends PHPUnitTestCase {}
```

`tests/Pest.php`:
```php
<?php

declare(strict_types=1);

use Oltrematica\FakeParking\Tests\TestCase;
use Oltrematica\FakeParking\Tests\UnitTestCase;

uses(TestCase::class)->in(__DIR__.'/Feature');
uses(UnitTestCase::class)->in(__DIR__.'/Unit');
```

`tests/ArchTest.php`:
```php
<?php

declare(strict_types=1);

arch('it will not use debugging functions')
    ->expect(['dd', 'dump', 'ray'])
    ->each->not->toBeUsed();
```

`.gitignore`:
```
/vendor
/build
composer.lock
.phpunit.cache
.phpunit.result.cache
```

- [ ] **Step 6: Install dependencies**

Run: `composer install`
Expected: dipendenze risolte (parking-hub via path repo, resto da packagist), `vendor/bin/pest` presente.

- [ ] **Step 7: Commit**

```bash
git add -A
git commit -m "chore: scaffold laravel-fake-parking package"
```

---

### Task 2: `ParkingOutcome` enum + `OutcomeDecision` value object

**Files:**
- Create: `src/Enums/ParkingOutcome.php`
- Create: `src/Support/OutcomeDecision.php`
- Test: `tests/Unit/ParkingOutcomeTest.php`

**Interfaces:**
- Produces:
  - `ParkingOutcome` (enum string: `GREEN='green'`, `FUCHSIA='fuchsia'`, `RED='red'`), `isValidParking(): bool`, `overflowDrawRange(): array{float,float}` (range da cui estrarre l'overflow% per quel bucket; green ⇒ `[0.0, 0.0]`).
  - `OutcomeDecision { ParkingOutcome $outcome; int $durationMinutes; float $overflowPercent }` (readonly).

- [ ] **Step 1: Write the failing test** — `tests/Unit/ParkingOutcomeTest.php`

```php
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
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/pest tests/Unit/ParkingOutcomeTest.php`
Expected: FAIL ("Class ParkingOutcome not found").

- [ ] **Step 3: Implement** — `src/Enums/ParkingOutcome.php`

```php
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
```

And `src/Support/OutcomeDecision.php`:

```php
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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/pest tests/Unit/ParkingOutcomeTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Enums/ParkingOutcome.php src/Support/OutcomeDecision.php tests/Unit/ParkingOutcomeTest.php
git commit -m "feat: add ParkingOutcome enum and OutcomeDecision value object"
```

---

### Task 3: `OutcomeSelector`

**Files:**
- Create: `src/Support/OutcomeSelector.php`
- Test: `tests/Unit/OutcomeSelectorTest.php`

**Interfaces:**
- Consumes: `ParkingOutcome`, `OutcomeDecision`.
- Produces: `OutcomeSelector`:
  - `__construct(array{green:int,red:int,fuchsia:int} $weights, bool $deterministic, array{min:int,max:int} $durationRange)`
  - `select(string $plate): OutcomeDecision`
  - Determinismo: con `$deterministic = true`, `select()` è funzione pura della targa normalizzata `strtoupper(trim($plate))`.

- [ ] **Step 1: Write the failing test** — `tests/Unit/OutcomeSelectorTest.php`

```php
<?php

declare(strict_types=1);

use Oltrematica\FakeParking\Enums\ParkingOutcome;
use Oltrematica\FakeParking\Support\OutcomeSelector;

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
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/pest tests/Unit/OutcomeSelectorTest.php`
Expected: FAIL ("Class OutcomeSelector not found").

- [ ] **Step 3: Implement** — `src/Support/OutcomeSelector.php`

```php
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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/pest tests/Unit/OutcomeSelectorTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Support/OutcomeSelector.php tests/Unit/OutcomeSelectorTest.php
git commit -m "feat: add deterministic OutcomeSelector"
```

---

### Task 4: `ResponseFactory`

**Files:**
- Create: `src/Support/ResponseFactory.php`
- Test: `tests/Unit/ResponseFactoryTest.php`

**Interfaces:**
- Consumes: `OutcomeDecision`, `ParkingOutcome`; from parking-hub: `ParkingValidationResponseData`, `PurchasedParkingData`, `ProviderInteractionStatus`.
- Produces: `ResponseFactory::build(OutcomeDecision $decision, string $plate, CarbonInterface $verificationTimestamp, CarbonInterface $requestTimestamp): ParkingValidationResponseData`.

- [ ] **Step 1: Write the failing test** — `tests/Unit/ResponseFactoryTest.php`

Nota: il test cardine usa la *stessa* logica di parking-hub (`findClosestParkingRange`) per ricavare l'overflow% reale e verificare il bucket di colore.

```php
<?php

declare(strict_types=1);

use Carbon\Carbon;
use Oltrematica\FakeParking\Enums\ParkingOutcome;
use Oltrematica\FakeParking\Support\OutcomeDecision;
use Oltrematica\FakeParking\Support\ResponseFactory;
use Oltrematica\ParkingHub\Enums\ProviderInteractionStatus;

function overflowPercentOf(\Oltrematica\ParkingHub\DTOs\ParkingValidationResponseData $dto, Carbon $at): float
{
    $range = $dto->findClosestParkingRange($at);
    if ($range['duration_minutes'] === null || $range['duration_minutes'] === 0) {
        return 0.0;
    }

    return ($range['overflow_minutes'] / $range['duration_minutes']) * 100;
}

it('builds a currently-valid parking for green (overflow <= 10%)', function (): void {
    $verif = Carbon::parse('2026-06-29 12:00:00');
    $dto = (new ResponseFactory())->build(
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
    $dto = (new ResponseFactory())->build(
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
    $dto = (new ResponseFactory())->build(
        new OutcomeDecision(ParkingOutcome::RED, 120, 75.0),
        'AA123BB',
        $verif,
        $verif,
    );

    expect($dto->isValid)->toBeFalse()
        ->and(overflowPercentOf($dto, $verif))->toBeGreaterThan(50.0);
});
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/pest tests/Unit/ResponseFactoryTest.php`
Expected: FAIL ("Class ResponseFactory not found").

- [ ] **Step 3: Implement** — `src/Support/ResponseFactory.php`

```php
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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/pest tests/Unit/ResponseFactoryTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Support/ResponseFactory.php tests/Unit/ResponseFactoryTest.php
git commit -m "feat: add ResponseFactory building bucket-calibrated DTO"
```

---

### Task 5: `FakeParkingValidator`

**Files:**
- Create: `src/Support/FakeParkingValidator.php`
- Test: `tests/Feature/FakeParkingValidatorTest.php`

**Interfaces:**
- Consumes: `OutcomeSelector`, `ResponseFactory`; from parking-hub: `ParkingValidator`, `ParkingValidationResponseData`, `ProviderInteractionStatus`.
- Produces: `FakeParkingValidator implements ParkingValidator`, `__construct(array $config = [])`, `checkPlate(string $plateNumber, ?CarbonInterface $verificationDateTime): ParkingValidationResponseData`.

- [ ] **Step 1: Write the failing test** — `tests/Feature/FakeParkingValidatorTest.php`

```php
<?php

declare(strict_types=1);

use Carbon\Carbon;
use Oltrematica\FakeParking\Support\FakeParkingValidator;
use Oltrematica\ParkingHub\Contracts\ParkingValidator;
use Oltrematica\ParkingHub\Enums\ProviderInteractionStatus;

it('implements the ParkingValidator contract', function (): void {
    expect(new FakeParkingValidator())->toBeInstanceOf(ParkingValidator::class);
});

it('works with an empty config using built-in defaults', function (): void {
    $dto = (new FakeParkingValidator())->checkPlate('AA123BB', Carbon::parse('2026-06-29 12:00:00'));

    expect($dto->responseStatus)->toBe(ProviderInteractionStatus::SUCCESS_OK)
        ->and($dto->plate)->toBe('AA123BB')
        ->and($dto->purchasedParkings)->toHaveCount(1);
});

it('defaults verification timestamp to now when null', function (): void {
    Carbon::setTestNow('2026-06-29 09:30:00');
    $dto = (new FakeParkingValidator())->checkPlate('AA123BB', null);

    expect($dto->verificationTimestamp->toDateTimeString())->toBe('2026-06-29 09:30:00');
    Carbon::setTestNow();
});

it('is deterministic across instances for the same plate', function (): void {
    $verif = Carbon::parse('2026-06-29 12:00:00');
    $a = (new FakeParkingValidator())->checkPlate('ZZ999ZZ', $verif);
    $b = (new FakeParkingValidator())->checkPlate('ZZ999ZZ', $verif);

    expect($b->isValid)->toBe($a->isValid)
        ->and($b->parkingEndTime->toDateTimeString())->toBe($a->parkingEndTime->toDateTimeString());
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
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/pest tests/Feature/FakeParkingValidatorTest.php`
Expected: FAIL ("Class FakeParkingValidator not found").

- [ ] **Step 3: Implement** — `src/Support/FakeParkingValidator.php`

```php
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

        return (new ResponseFactory())->build(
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
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/pest tests/Feature/FakeParkingValidatorTest.php`
Expected: PASS.

- [ ] **Step 5: Run the whole suite + static analysis + format**

Run: `vendor/bin/pest && vendor/bin/phpstan analyse --memory-limit=2G && vendor/bin/pint --test`
Expected: tutti verdi (eventuale `pint` → `vendor/bin/pint` per autofix).

- [ ] **Step 6: Commit**

```bash
git add src/Support/FakeParkingValidator.php tests/Feature/FakeParkingValidatorTest.php
git commit -m "feat: add FakeParkingValidator wiring selector and factory"
```

---

### Task 6: README + verifica finale

**Files:**
- Create: `README.md`

**Interfaces:**
- Produces: documentazione d'uso e di registrazione del driver nell'app parking-hub.

- [ ] **Step 1: Write `README.md`** (in italiano)

````markdown
# Laravel Fake Parking

Driver di parcheggio **fake** per [`oltrematica/laravel-parking-hub`](https://github.com/oltrematica/laravel-parking-hub).
Pensato per ambienti **demo**: senza alcuna API esterna, letta una targa restituisce un
esito stabile-per-targa che l'hub rende come pallino verde / fucsia / rosso.

## Installazione

```bash
composer require oltrematica/laravel-fake-parking
```

Il `ServiceProvider` è auto-registrato. Config opzionale:

```bash
php artisan vendor:publish --tag=fake-parking-config
```

## Esiti

| Esito     | Default | Significato                      | Come è costruito                          |
|-----------|---------|----------------------------------|-------------------------------------------|
| 🟢 Verde  | 65      | OK, sforamento tollerabile       | Parcheggio valido ora (overflow 0%)       |
| 🔴 Rosso  | 20      | Violazione significativa         | Parcheggio scaduto, overflow > 50%        |
| 🟣 Fucsia | 3       | Avvertenza, sforamento moderato  | Parcheggio scaduto, 10% < overflow ≤ 50%  |

I pesi vengono **normalizzati a 100%** sulla loro somma. La `whitelist` non è producibile
da un provider e quindi non è gestita.

## Registrazione come driver

Nel `config/parking-hub.php` dell'applicazione, aggiungi una voce nei `drivers`:

```php
'fake' => [
    'class' => \Oltrematica\FakeParking\Support\FakeParkingValidator::class,
    // tutte opzionali — senza, valgono i default 65/20/3, deterministico, 30–180 min:
    'probabilities' => ['green' => 65, 'red' => 20, 'fuchsia' => 3],
    'deterministic' => true,
    'duration'      => ['min' => 30, 'max' => 180],
],
```

Per usarlo come default: `PARKING_HUB_DEFAULT_DRIVER=fake`.

## Uso

```php
use Oltrematica\ParkingHub\Facades\ParkingHub;
use Carbon\Carbon;

$response = ParkingHub::driver('fake')->checkPlate('AA123BB', Carbon::now());
```

Con `deterministic = true` la stessa targa produce sempre lo stesso esito.
````

- [ ] **Step 2: Run full verification**

Run: `vendor/bin/pint && vendor/bin/pest && vendor/bin/phpstan analyse --memory-limit=2G`
Expected: tutto verde.

- [ ] **Step 3: Commit**

```bash
git add README.md
git commit -m "docs: add README"
```

---

## Self-Review

- **Spec coverage:** distribuzione configurabile/normalizzata (Task 5 config + Task 3 pick) ✓; determinismo per targa (Task 3) ✓; solo colori/SUCCESS_OK (Task 4) ✓; mappatura colore verificata con la logica di parking-hub (Task 4) ✓; un solo `PurchasedParkingData` (Task 4) ✓; ServiceProvider merge+publish (Task 1) ✓; dipendenza esplicita da parking-hub (Task 1) ✓; tooling pint/phpstan/rector/pest (Task 1) ✓; README + registrazione driver (Task 6) ✓.
- **Type consistency:** `OutcomeDecision{outcome,durationMinutes,overflowPercent}`, `OutcomeSelector::select(): OutcomeDecision`, `ResponseFactory::build(OutcomeDecision,string,CarbonInterface,CarbonInterface)`, `ParkingOutcome::{isValidParking,overflowDrawRange}` coerenti in tutti i task ✓.
- **Placeholder scan:** nessun TODO/TBD; ogni step ha codice completo ✓.
