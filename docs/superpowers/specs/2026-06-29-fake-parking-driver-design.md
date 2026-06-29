# Fake Parking Driver — Design

**Pacchetto:** `oltrematica/laravel-fake-parking`
**Data:** 2026-06-29
**Stato:** approvato

## Obiettivo

Fornire un driver di parcheggio "fake" per l'hub `oltrematica/laravel-parking-hub`, da
usare in ambiente demo **senza alcuna API esterna attiva**. Letta una targa, il driver
produce un esito casuale (ma stabile per targa) che, a valle, l'app `parking-hub` rende
come uno dei tre colori previsti.

Distribuzione richiesta (default):

| Esito       | Peso default | Significato                       |
|-------------|--------------|-----------------------------------|
| 🟢 Verde    | 65           | OK, sforamento tollerabile        |
| 🔴 Rosso    | 20           | Violazione significativa          |
| 🟣 Fucsia   | 3            | Avvertenza, sforamento moderato   |

La `whitelist` (≈12% nella richiesta originale) **non è producibile dal provider** ed è
fuori scope. I pesi sono configurabili e vengono **normalizzati a 100%**: con i default
65/20/3 le proporzioni effettive sono verde ~73,9%, rosso ~22,7%, fucsia ~3,4%.

## Contesto: come nasce il colore

Il colore **non è un campo del DTO**. L'app consumante `parking-hub` lo calcola a valle
partendo da `ParkingValidationResponseData::findClosestParkingRange()`, che restituisce
`duration_minutes` e `overflow_minutes`. La percentuale di sforamento è
`overflow_percentage = overflow_minutes / duration_minutes × 100`, mappata così:

| Colore     | Condizione                                       |
|------------|--------------------------------------------------|
| 🟢 Verde   | `overflow_percentage ≤ 10%` (o parcheggio valido) |
| 🟣 Fucsia  | `10% < overflow_percentage ≤ 50%`                |
| 🔴 Rosso   | `overflow_percentage > 50%` o dato nullo         |

Di conseguenza il fake driver **non dichiara un colore**: fabbrica un
`PurchasedParkingData` (start/end relativi a `verificationDateTime`) il cui rapporto di
sforamento cade nel bucket voluto.

## Contratto implementato

```php
namespace Oltrematica\ParkingHub\Contracts;

interface ParkingValidator
{
    public function checkPlate(
        string $plateNumber,
        ?CarbonInterface $verificationDateTime
    ): ParkingValidationResponseData;
}
```

Il DTO restituito (`Oltrematica\ParkingHub\DTOs\ParkingValidationResponseData`) ha:
`responseStatus`, `plate`, `requestTimestamp`, `verificationTimestamp`, `isValid`,
`parkingEndTime`, `purchasedParkings` (array di `PurchasedParkingData{startDateTime, endDateTime}`).

## Mappatura esito → DTO fabbricato

Tutte le risposte usano `ProviderInteractionStatus::SUCCESS_OK`. `verificationTimestamp`
= `verificationDateTime ?? now()`; `requestTimestamp` = `now()`.

| Esito     | Costruzione del `PurchasedParkingData`                         | `isValid` | `parkingEndTime` | overflow% risultante |
|-----------|---------------------------------------------------------------|-----------|------------------|----------------------|
| 🟢 Verde  | Valido ora: `start = verif − durata/2`, `end = verif + durata/2` | `true`  | `end` (futuro)   | 0% (≤10%)            |
| 🟣 Fucsia | Scaduto: `end = verif − overflowMin`, `start = end − durata`   | `false`   | `end` (passato)  | estratto in (10%,50%]|
| 🔴 Rosso  | Scaduto: `end = verif − overflowMin`, `start = end − durata`   | `false`   | `end` (passato)  | estratto in (50%,100%]|

dove `durata` è in minuti (default range 30–180) e
`overflowMin = round(durata × overflow% / 100)`.

`purchasedParkings` contiene sempre **un** elemento (il parcheggio fabbricato), così che
`findClosestParkingRange()` lo selezioni come closest.

## Selezione deterministica

- `deterministic = true` (default): seed derivato dalla targa normalizzata
  (`strtoupper(trim($plate))`). Da `md5($plateNorm)` si estraggono slice numeriche
  indipendenti per: (1) pick pesato del bucket, (2) durata base in [min,max],
  (3) overflow% entro il range del bucket. **Nessun uso dello stato globale RNG**
  (niente `mt_srand`) → funzione pura e testabile; la stessa targa dà sempre lo stesso esito.
- `deterministic = false`: gli stessi tre valori sono estratti con `random_int`.

Pick pesato: dati i pesi `g, r, f`, `total = g + r + f`; un intero pseudo-casuale in
`[0, total)` seleziona Verde se `< g`, Rosso se `< g + r`, altrimenti Fucsia. La
normalizzazione a 100% è quindi implicita nell'uso di `total`.

## Componenti (con confini chiari)

```
src/
├── FakeParkingServiceProvider.php   # mergeConfigFrom + publishes; NON registra il driver
├── Enums/ParkingOutcome.php         # GREEN/FUCHSIA/RED + range overflow% di ciascun bucket
├── Support/OutcomeSelector.php      # (targa, pesi, deterministic) → ParkingOutcome
├── Support/ResponseFactory.php      # (ParkingOutcome, targa, verif, durata, overflow%) → ParkingValidationResponseData
└── Support/FakeParkingValidator.php # implements ParkingValidator; orchestra Selector + Factory; legge $config con default
```

- **ParkingOutcome** (enum): definisce per ogni caso il range di overflow% e se è "valido".
- **OutcomeSelector**: input targa + pesi + flag `deterministic` + range durata; **tutta** la
  derivazione pseudo-casuale (bucket, durata, overflow%) avviene qui, in un unico punto.
  Output: un value object `OutcomeDecision { ParkingOutcome outcome, int durationMinutes,
  float overflowPercent }`. Per il bucket Verde `overflowPercent = 0`.
- **ResponseFactory**: pura, senza I/O e senza alcuna casualità; riceve `OutcomeDecision` +
  targa + `verificationDateTime` + `requestTimestamp` e costruisce il
  `ParkingValidationResponseData` applicando la tabella di mappatura esito → DTO.
- **FakeParkingValidator**: `__construct(array $config = [])` con default robusti
  (`probabilities` 65/20/3, `deterministic` true, `duration` 30–180). Valida i tipi e
  lancia `InvalidArgumentException` su config malformata (pesi non interi ≥ 0, somma > 0,
  `duration.min ≤ duration.max`). `checkPlate()` delega a Selector + Factory.

## Configurazione

`config/fake-parking.php` (default documentati, pubblicabile con tag `fake-parking-config`):

```php
return [
    'probabilities' => [
        'green'   => env('FAKE_PARKING_PROB_GREEN', 65),
        'red'     => env('FAKE_PARKING_PROB_RED', 20),
        'fuchsia' => env('FAKE_PARKING_PROB_FUCHSIA', 3),
    ],
    'deterministic' => env('FAKE_PARKING_DETERMINISTIC', true),
    'duration' => [
        'min' => env('FAKE_PARKING_DURATION_MIN', 30),
        'max' => env('FAKE_PARKING_DURATION_MAX', 180),
    ],
];
```

Nota: a runtime il `ParkingHubManager` passa al costruttore **l'entry
`parking-hub.drivers.fake`**, non `config('fake-parking')`. Quindi `fake-parking.php` è la
fonte documentale dei default; per attivarli l'utente o li copia nell'entry `drivers.fake`
o usa lo spread `array_merge(['class' => ...], config('fake-parking'))`. Senza alcuna
chiave extra valgono i default interni del costruttore.

## Registrazione nell'app `parking-hub`

Il pacchetto non si auto-registra come driver (come easypark). Nel `config/parking-hub.php`
dell'app:

```php
'fake' => [
    'class' => \Oltrematica\FakeParking\Support\FakeParkingValidator::class,
    // tutte opzionali:
    'probabilities' => ['green' => 65, 'red' => 20, 'fuchsia' => 3],
    'deterministic' => true,
    'duration'      => ['min' => 30, 'max' => 180],
],
```

Minimo funzionante: `'fake' => ['class' => \Oltrematica\FakeParking\Support\FakeParkingValidator::class]`.

## Dipendenze

`require`:
- `php: ^8.3`
- `illuminate/contracts: ^10.0|^11.0|^12.0|^13.0`
- `oltrematica/laravel-parking-hub` (contratto + DTO + enum; trascina `spatie/laravel-data`)

`require-dev` (allineato a easypark): pest + plugin laravel/arch, orchestra/testbench,
larastan, laravel/pint, rector + driftingly/rector-laravel, nunomaduro/collision,
phpstan extension-installer e regole.

Auto-discovery: `extra.laravel.providers = ["Oltrematica\\FakeParking\\FakeParkingServiceProvider"]`.

## Strategia di test (Pest + Orchestra Testbench)

1. **Mapping colore (test cardine):** per ogni esito, preso il DTO prodotto, calcolare
   `findClosestParkingRange(verificationTimestamp)` e verificare che
   `overflow_minutes / duration_minutes × 100` ricada nel bucket atteso (Verde ≤10 / Fucsia
   (10,50] / Rosso (50,100]). Usa la stessa logica di parking-hub → garantisce il colore reale.
2. **Determinismo:** stessa targa → stesso esito su N chiamate ripetute (con `deterministic=true`).
3. **Distribuzione:** su ~10.000 targhe pseudo-uniformi, le proporzioni dei bucket
   approssimano i pesi normalizzati entro tolleranza statistica.
4. **isValid:** Verde → `true`; Fucsia/Rosso → `false`.
5. **responseStatus:** sempre `SUCCESS_OK`; `purchasedParkings` ha sempre 1 elemento.
6. **Config:** default applicati con entry minima; `InvalidArgumentException` su config
   malformata (pesi negativi, somma 0, `min > max`).
7. **Arch test:** nessun uso di `dd`/`dump`/`ray`.

## File di supporto

`composer.json`, `pint.json` (preset laravel, declare_strict_types ecc. come easypark),
`phpstan.neon.dist` (level max), `rector.php`, `phpunit.xml.dist`, `README.md` (in italiano,
con esempio di registrazione driver), workflow GitHub (run-tests, phpstan, pint).

## Fuori scope

- Esito `whitelist`.
- Simulazione di errori provider (`ERROR_*`): la risposta è sempre `SUCCESS_OK`.
- Persistenza/stato tra richieste oltre al determinismo basato su hash della targa.
