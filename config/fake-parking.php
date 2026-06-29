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
