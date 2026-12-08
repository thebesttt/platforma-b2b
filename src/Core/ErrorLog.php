<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Dziennik błędów aplikacji w bazie: ekran w Administracji i pozycja „Błędy aplikacji” w stanie źródeł danych.
 *
 * Pełny opis błędu (z kontekstem) jest w logach hostingu. Tutaj trafia skrót, który da się pokazać administratorowi:
 * adresy e-mail, długie liczby (NIP, telefon, PESEL) i tokeny są zamaskowane, bo administrator widzi liczby, nie dane firm.
 * Ten sam błąd w tej samej godzinie to jeden wiersz z licznikiem, więc seria błędów nie zapełni bazy.
 * Zapis nigdy nie przerywa obsługi zapytania: gdy baza nie działa, błąd zostaje tylko w logach hostingu.
 */
final class ErrorLog
{
    public const KEEP_DAYS = 30;
    private const MAX_MESSAGE = 500;
    private static bool $busy = false;

    public static function record(\Throwable $e, ?Request $r = null, ?string $kind = null): void
    {
        $short = substr((string) strrchr('\\' . get_class($e), '\\'), 1);
        self::note($kind ?? $short, $e->getMessage(), self::place($e->getFile(), $e->getLine()), $r?->method, $r?->path);
    }

    /** Błąd krytyczny (np. brak pamięci) z funkcji wywoływanej po zakończeniu skryptu. */
    public static function fatal(array $err, ?Request $r = null): void
    {
        self::note('fatal', (string) ($err['message'] ?? ''), self::place((string) ($err['file'] ?? ''), (int) ($err['line'] ?? 0)), $r?->method, $r?->path);
    }

    /** Dowolny błąd z opisu (np. zadanie dzienne zakończone wyjątkiem). */
    public static function note(string $kind, string $message, string $place, ?string $method = null, ?string $path = null): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            $masked = self::mask($message);
            $kind = mb_substr($kind !== '' ? $kind : 'błąd', 0, 60);
            $place = mb_substr($place, 0, 200);
            $fingerprint = sha1($kind . '|' . $place . '|' . preg_replace('/\d+/', '#', $masked));
            $now = now_utc();
            Db::get()->run(
                'INSERT INTO app_errors (fingerprint, hour_utc, kind, message, place, method, path, hits, first_at, last_at) VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
                 ON CONFLICT (fingerprint, hour_utc) DO UPDATE SET hits = app_errors.hits + 1, last_at = excluded.last_at',
                [$fingerprint, gmdate('Y-m-d H'), $kind, $masked, $place, $method !== null ? mb_substr($method, 0, 10) : null, $path !== null ? self::maskPath($path) : null, $now, $now]
            );
        } catch (\Throwable $x) {
            error_log('[app] dziennik błędów niedostępny: ' . $x->getMessage());
        } finally {
            self::$busy = false;
        }
    }

    /** Adresy e-mail, długie liczby i tokeny zastąpione opisem. */
    public static function mask(string $s): string
    {
        $s = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[e-mail]', $s) ?? '';
        $s = preg_replace('/[A-Za-z0-9_\-]{24,}/', '[token]', $s) ?? '';
        $s = preg_replace('/\d[\d \-]{4,}\d/', '[liczba]', $s) ?? '';
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
        return mb_strlen($s) > self::MAX_MESSAGE ? mb_substr($s, 0, self::MAX_MESSAGE - 1) . '…' : ($s !== '' ? $s : '(bez opisu)');
    }

    /** Adres bez parametrów; długie fragmenty (tokeny raportów, stron zgody) zastąpione wielokropkiem. */
    public static function maskPath(string $path): string
    {
        $path = (string) strtok($path, '?');
        $path = preg_replace('#(?<=/)[A-Za-z0-9_\-]{16,}#', '…', $path) ?? '';
        return mb_substr($path, 0, 200);
    }

    private static function place(string $file, int $line): string
    {
        static $root = null;
        $root ??= rtrim((string) (realpath(defined('APP_ROOT') ? APP_ROOT : '') ?: ''), '/') . '/';
        return ($root !== '/' && str_starts_with($file, $root) ? substr($file, strlen($root)) : basename($file)) . ($line > 0 ? ':' . $line : '');
    }

    /**
     * Błędy z ostatnich dni, ten sam błąd raz, z łączną liczbą wystąpień.
     * @return array<int, array{kind: string, message: string, place: ?string, method: ?string, path: ?string, hits: int, first_at: string, last_at: string}>
     */
    public static function recent(int $days = self::KEEP_DAYS, int $limit = 20): array
    {
        $rows = Db::get()->all(
            'SELECT fingerprint, MAX(kind) AS kind, MAX(message) AS message, MAX(place) AS place, MAX(method) AS method, MAX(path) AS path,
                    SUM(hits) AS hits, MIN(first_at) AS first_at, MAX(last_at) AS last_at
               FROM app_errors WHERE last_at >= ? GROUP BY fingerprint ORDER BY MAX(last_at) DESC LIMIT ' . max(1, $limit),
            [gmdate('Y-m-d H:i:s', time() - $days * 86400)]
        );
        return array_map(static fn (array $r): array => ['hits' => (int) $r['hits']] + $r, $rows);
    }

    /**
     * Podsumowanie z ostatnich godzin do stanu źródeł danych.
     * @return array{events: int, kinds: int, top: ?array{message: string, place: ?string, hits: int}}
     */
    public static function summary(int $hours = 24): array
    {
        $since = gmdate('Y-m-d H', time() - $hours * 3600);
        $rows = Db::get()->all(
            'SELECT fingerprint, MAX(message) AS message, MAX(place) AS place, SUM(hits) AS hits FROM app_errors WHERE hour_utc > ? GROUP BY fingerprint ORDER BY SUM(hits) DESC',
            [$since]
        );
        $top = $rows[0] ?? null;
        return [
            'events' => array_sum(array_map(static fn (array $r): int => (int) $r['hits'], $rows)),
            'kinds' => count($rows),
            'top' => $top ? ['message' => (string) $top['message'], 'place' => $top['place'], 'hits' => (int) $top['hits']] : null,
        ];
    }

    public static function prune(int $days = self::KEEP_DAYS): int
    {
        return Db::get()->run('DELETE FROM app_errors WHERE last_at < ?', [gmdate('Y-m-d H:i:s', time() - $days * 86400)])->rowCount();
    }
}
