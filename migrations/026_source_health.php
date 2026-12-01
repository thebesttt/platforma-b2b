<?php
/** Stan źródeł danych: liczby z każdego zadania dziennego, żeby wykryć źródło, które przestało działać bez błędu. */

use App\Core\Schema;

return static function (Schema $s): void {
    $s->table('health_runs', [
        'id' => 'id',
        'checks_json' => 'text NOT NULL',     // wynik każdego sprawdzenia: stan, liczba, opis
        'created_at' => 'ts NOT NULL',
    ], ['index' => [['created_at']]]);
};
