<?php
/** Dziennik błędów aplikacji: ten sam błąd w tej samej godzinie to jeden wiersz z licznikiem. */

use App\Core\Schema;

return static function (Schema $s): void {
    $s->table('app_errors', [
        'id' => 'id',
        'fingerprint' => 'text NOT NULL',   // skrót z rodzaju, miejsca i treści bez liczb
        'hour_utc' => 'text NOT NULL',      // godzina UTC, np. 2026-12-08 09
        'kind' => 'text NOT NULL',          // klasa wyjątku, „fatal”, „widget” albo „cron”
        'message' => 'text NOT NULL',       // treść z zamaskowanymi adresami e-mail, numerami i tokenami
        'place' => 'text',                  // plik:linia albo nazwa zadania
        'method' => 'text',
        'path' => 'text',                   // adres bez parametrów, z zamaskowanymi tokenami
        'hits' => 'int NOT NULL DEFAULT 1',  // ile razy w tej godzinie
        'first_at' => 'ts NOT NULL',
        'last_at' => 'ts NOT NULL',
    ], ['unique' => [['fingerprint', 'hour_utc']], 'index' => [['last_at']]]);
};
