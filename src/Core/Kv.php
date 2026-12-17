<?php

declare(strict_types=1);

namespace App\Core;

/** Pamięć podręczna i liczniki (limity zapytań) w bazie. */
final class Kv
{
    public static function get(string $key): mixed
    {
        $row = Db::get()->one('SELECT v, expires_at FROM kv WHERE k = ?', [$key]);
        if (!$row || ($row['expires_at'] !== null && (int) $row['expires_at'] < time())) {
            return null;
        }
        return json_decode((string) $row['v'], true);
    }

    public static function set(string $key, mixed $value, ?int $ttl = null): void
    {
        Db::get()->upsert('kv', [
            'k' => $key,
            'v' => json_out($value),
            'expires_at' => $ttl ? time() + $ttl : null,
        ], ['k'], null, false);
    }

    public static function forget(string $key): void
    {
        Db::get()->run('DELETE FROM kv WHERE k = ?', [$key]);
    }

    /** Zwiększa licznik w oknie czasowym; zwraca nową wartość. */
    public static function hit(string $key, int $window): int
    {
        return self::add($key, 1, $window);
    }

    /**
     * Dodaje $delta do licznika w oknie czasowym jednym zapytaniem i zwraca nową wartość.
     * Jedno zapytanie zamiast odczytu i zapisu: dwa równoległe żądania nie dostaną tej samej wartości,
     * więc limitu nie da się przekroczyć serią jednoczesnych zapytań. Okno liczy się od pierwszego trafienia.
     * Liczniki zapisane dawniej przez set() jako tekst JSON („"5"”) też się liczą: cudzysłowy pomijamy.
     */
    public static function add(string $key, int $delta, int $window): int
    {
        $now = time();
        $v = Db::get()->val(
            'INSERT INTO kv (k, v, expires_at) VALUES (?, ?, ?)
                ON CONFLICT (k) DO UPDATE SET
                    v = CASE WHEN kv.expires_at IS NOT NULL AND kv.expires_at < ? THEN excluded.v
                        ELSE CAST(CAST(REPLACE(kv.v, \'"\', \'\') AS INTEGER) + ? AS TEXT) END,
                    expires_at = CASE WHEN kv.expires_at IS NULL OR kv.expires_at < ? THEN excluded.expires_at ELSE kv.expires_at END
                RETURNING v',
            [$key, (string) $delta, $now + max(1, $window), $now, $delta, $now]
        );
        return (int) $v;
    }

    /**
     * Blokada na czas $ttl sekund: true, gdy udało się ją założyć (nikt inny jej nie trzyma).
     * Chroni przed dwoma równoległymi przebiegami tej samej pracy (np. zadania cykliczne uruchomione dwa razy).
     */
    public static function lock(string $key, int $ttl, string $owner = '1'): bool
    {
        $db = Db::get();
        $db->run('DELETE FROM kv WHERE k = ? AND expires_at IS NOT NULL AND expires_at < ?', [$key, time()]);
        return $db->run('INSERT INTO kv (k, v, expires_at) VALUES (?, ?, ?) ON CONFLICT (k) DO NOTHING', [$key, $owner, time() + max(1, $ttl)])->rowCount() === 1;
    }

    /** Zwalnia blokadę. Z $owner tylko własną: blokady, którą w międzyczasie założył ktoś inny, nie ruszamy. */
    public static function unlock(string $key, ?string $owner = null): void
    {
        if ($owner === null) {
            self::forget($key);
            return;
        }
        Db::get()->run('DELETE FROM kv WHERE k = ? AND v = ?', [$key, $owner]);
    }

    public static function remember(string $key, int $ttl, callable $fn): mixed
    {
        $v = self::get($key);
        if ($v !== null) {
            return $v;
        }
        $v = $fn();
        if ($v !== null) {
            self::set($key, $v, $ttl);
        }
        return $v;
    }
}
