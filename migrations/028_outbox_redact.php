<?php
/**
 * Linki z tokenami w dzienniku wysyłki: od tej wersji zapisujemy je zamaskowane. Ta migracja maskuje wiadomości zapisane
 * wcześniej (nowe hasło, zaproszenia, wypisanie, raporty), żeby nie dało się ich odczytać z eksportu firmy ani z kopii bazy.
 */

use App\Core\Db;
use App\Core\Mailer;
use App\Core\Schema;

return static function (Schema $s): void {
    $db = Db::get();
    foreach ($db->all('SELECT id, body FROM outbox WHERE body IS NOT NULL') as $row) {
        $red = Mailer::redact((string) $row['body']);
        if ($red !== (string) $row['body']) {
            $db->update('outbox', ['body' => $red], 'id = ?', [(int) $row['id']]);
        }
    }
};
