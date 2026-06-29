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

## Testing

```bash
composer test
```
