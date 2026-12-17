<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Core\Config;
use App\Core\Db;
use App\Core\Holidays;
use App\Core\Kv;
use App\Core\Mailer;

/**
 * Stan źródeł danych po każdym zadaniu dziennym.
 *
 * Źródło potrafi przestać działać bez błędu: 1.12.2026 BZP odpowiadało, ale nie zwracało treści ogłoszeń. Dlatego panel
 * zapisuje liczby z każdego przebiegu (ile ogłoszeń, ile treści odczytanych, ile firm sprawdzonych) i ocenia je regułami.
 * Gdy źródło przechodzi w stan „nie działa”, administrator dostaje e-mail; drugi e-mail przychodzi, gdy źródło wróci.
 */
final class SourceHealth
{
    public const NAMES = [
        'bzp' => 'Przetargi z BZP',
        'ted' => 'Przetargi z TED',
        'bzp_results' => 'Wyniki przetargów: treść ogłoszeń z BZP',
        'plans' => 'Plany zamówień z BZP',
        'vat' => 'Biała lista VAT i KRS: obserwowane firmy',
        'google' => 'Google: Search Console i Analytics',
        'eu' => 'Lista projektów z funduszy UE',
        'mail' => 'Poczta: poranny przegląd',
        'tasks' => 'Pozostałe zadania dzienne',
        'app' => 'Błędy aplikacji',
    ];
    public const STATES = ['ok' => 'działa', 'warn' => 'do sprawdzenia', 'bad' => 'nie działa', 'off' => 'nie dotyczy'];
    public const KEEP_DAYS = 60;
    /** Przy co najmniej tylu próbach pobrania treści zero odczytanych to awaria, nie przypadek. */
    public const MIN_TRIED = 5;
    /** Od tylu błędów aplikacji w ciągu doby stan to „nie działa” (z e-mailem do administratorów), mniej to „do sprawdzenia”. */
    public const APP_ERRORS_BAD = 10;

    public static function today(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
    }

    /** Dzień roboczy: od poniedziałku do piątku i nie święto. */
    public static function workday(string $day): bool
    {
        return (int) date('N', strtotime($day . ' 12:00 UTC')) <= 5 && !Holidays::is($day);
    }

    /**
     * Ocena wyniku zadania dziennego (CronController::daily).
     * @return array<string, array{status: string, value: string, detail: string}>
     */
    public static function evaluate(array $out, ?string $today = null): array
    {
        $today ??= self::today();
        $yesterday = date('Y-m-d', strtotime($today . ' 12:00 UTC') - 86400);
        $afterWork = self::workday($yesterday);
        $c = [];
        $cnt = static fn (int $n, string $one, string $few, string $many): string => num_pl($n) . ' ' . plural($n, $one, $few, $many);
        $ads = static fn (int $n): string => $cnt($n, 'ogłoszenie', 'ogłoszenia', 'ogłoszeń');
        $firms = static fn (int $n): string => $cnt($n, 'firma', 'firmy', 'firm');
        $sites = static fn (int $n): string => $cnt($n, 'witryna', 'witryny', 'witryn');
        $set = static function (string $k, string $status, string $value, string $detail) use (&$c): void {
            $c[$k] = ['status' => $status, 'value' => $value, 'detail' => $detail];
        };
        $imp = (array) ($out['import'] ?? []);
        $impErr = array_map('strval', (array) ($imp['errors'] ?? []));
        $errFor = static fn (string $needle): array => array_values(array_filter($impErr, static fn (string $e): bool => stripos($e, $needle) !== false));

        // Przetargi z BZP: w dzień roboczy BZP publikuje setki ogłoszeń, więc zero po dniu roboczym to awaria.
        if (isset($out['import'])) {
            $n = (int) ($imp['bzp'] ?? 0);
            $e = $errFor('BZP');
            match (true) {
                (bool) $e => $set('bzp', 'bad', $ads($n), implode(' ', $e)),
                $n === 0 && $afterWork => $set('bzp', 'bad', $ads(0), 'Po dniu roboczym nie przyszło żadne nowe ogłoszenie. BZP mogło zmienić sposób udostępniania danych.'),
                default => $set('bzp', 'ok', $ads($n), $n === 0 ? 'Brak nowych ogłoszeń po dniu wolnym.' : 'Nowe ogłoszenia od ostatniego importu.'),
            };
            $t = (int) ($imp['ted'] ?? 0);
            $e = $errFor('TED');
            match (true) {
                (bool) $e => $set('ted', 'bad', $ads($t), implode(' ', $e)),
                $t === 0 && $afterWork => $set('ted', 'warn', $ads(0), 'Po dniu roboczym nie przyszło żadne ogłoszenie z TED. Jeden taki dzień się zdarza, kilka z rzędu to awaria.'),
                default => $set('ted', 'ok', $ads($t), 'Nowe ogłoszenia od ostatniego importu.'),
            };
        }
        // Wyniki przetargów: liczy się, czy BZP oddaje treść ogłoszeń, z których czytamy wykonawcę i cenę.
        if (isset($out['results'])) {
            $r = (array) $out['results'];
            $tried = (int) ($r['details_tried'] ?? 0);
            $done = (int) ($r['details'] ?? 0);
            $value = $tried ? num_pl($done) . ' z ' . num_pl($tried) . ' treści' : $cnt((int) ($r['rows'] ?? 0), 'wynik', 'wyniki', 'wyników');
            match (true) {
                isset($r['error']) => $set('bzp_results', 'bad', '-', (string) $r['error']),
                $tried >= self::MIN_TRIED && $done === 0 => $set('bzp_results', 'bad', $value, 'BZP nie zwraca treści ogłoszeń o wyniku. Bez niej nie ma wykonawcy, ceny ani liczby ofert.'),
                $tried >= 2 * self::MIN_TRIED && $done < $tried / 2 => $set('bzp_results', 'warn', $value, 'Odczytaliśmy mniej niż połowę treści. Reszta spróbuje się przy następnym imporcie.'),
                !empty($r['errors']) => $set('bzp_results', 'warn', $value, implode(' ', array_map('strval', (array) $r['errors']))),
                default => $set('bzp_results', 'ok', $value, 'Treść ogłoszeń o wyniku przychodzi.'),
            };
        }
        if (isset($out['plans'])) {
            $p = (array) $out['plans'];
            $err = isset($p['error']) ? [(string) $p['error']] : array_map('strval', (array) ($p['errors'] ?? []));
            $set('plans', $err ? 'warn' : 'ok', $cnt((int) ($p['plans'] ?? 0), 'plan', 'plany', 'planów'), $err ? implode(' ', $err) : 'Plany i zapowiedzi pobrane.');
        }
        // Obserwowane firmy: wykaz VAT ma dzienny limit zapytań, KRS bywa wolny.
        if (isset($out['watchlist'])) {
            $w = (array) $out['watchlist'];
            $checked = (int) ($w['checked'] ?? 0);
            $failed = (int) ($w['failed'] ?? 0);
            $blocked = (bool) Kv::get('wl:blocked:' . $today);
            match (true) {
                isset($w['error']) => $set('vat', 'bad', '-', (string) $w['error']),
                $failed > 0 && $checked === 0 => $set('vat', 'bad', '0 z ' . $firms($failed), 'Żadna obserwowana firma nie została odświeżona. Wykaz VAT albo KRS nie odpowiada.'),
                $blocked => $set('vat', 'warn', $firms($checked), 'Dzienny limit zapytań do wykazu VAT wyczerpany: odblokuje się o północy.'),
                $failed > 0 => $set('vat', 'warn', num_pl($checked) . ' z ' . $firms($checked + $failed), 'Części firm nie udało się odświeżyć. Spróbujemy jutro.'),
                $checked === 0 => $set('vat', 'off', $firms(0), 'Dziś nie było firm do odświeżenia.'),
                default => $set('vat', 'ok', $firms($checked), 'Obserwowane firmy odświeżone.'),
            };
        }
        if (isset($out['seo'])) {
            $s = (array) $out['seo'];
            $ok = (int) ($s['google'] ?? 0);
            $errors = (int) ($s['errors'] ?? 0);
            match (true) {
                isset($s['error']) => $set('google', 'bad', '-', (string) $s['error']),
                $errors > 0 && $ok === 0 => $set('google', 'bad', $sites(0), 'Żadna witryna nie pobrała danych. Sprawdź klucz Google i uprawnienia w Search Console (Widoczność, Dane i połączenia).'),
                $errors > 0 => $set('google', 'warn', $sites($ok), num_pl($errors) . ' ' . plural($errors, 'pobranie się nie udało', 'pobrania się nie udały', 'pobrań się nie udało') . '. Szczegóły w zakładce Dane i połączenia każdej witryny.'),
                $ok === 0 => $set('google', 'off', $sites(0), 'Żadna witryna nie ma stałego połączenia z Google.'),
                default => $set('google', 'ok', $sites($ok), 'Dane z Google pobrane.'),
            };
        }
        if (isset($out['eu_projects'])) {
            $e = (array) $out['eu_projects'];
            $err = isset($e['error']) ? [(string) $e['error']] : array_map('strval', (array) ($e['errors'] ?? []));
            $set('eu', $err ? 'warn' : 'ok', !empty($e['skipped']) ? 'bez zmian' : 'nowy plik', $err ? implode(' ', $err) : 'Lista projektów sprawdzona.');
        }
        $set('mail', Mailer::enabled() ? 'ok' : 'bad', Mailer::enabled() ? $cnt((int) ($out['digest']['sent'] ?? 0), 'e-mail', 'e-maile', 'e-maili') : '-',
            Mailer::enabled() ? 'Poranny przegląd wysłany.' : 'Wysyłka e-maili nie jest skonfigurowana (RESEND_API_KEY i MAIL_FROM). Bez niej nie działają powiadomienia, reset hasła ani ten alarm.');
        // Pozostałe zadania: każde, które rzuciło wyjątek.
        $names = ['inbound' => 'zapytania ze strony', 'prospects' => 'potencjalni klienci', 'content_audits' => 'audyty treści', 'grants' => 'nabory dotacji', 'monitors' => 'monitory', 'reports' => 'raporty miesięczne', 'digest' => 'poranny przegląd'];
        $broken = [];
        foreach ($names as $k => $label) {
            if (isset($out[$k]['error'])) {
                $broken[] = $label . ' (' . truncate((string) $out[$k]['error'], 120) . ')';
            }
        }
        $set('tasks', $broken ? 'warn' : 'ok', $broken ? count($broken) . ' z błędem' : 'bez błędów', $broken ? 'Nie zakończyły się: ' . implode('; ', $broken) . '.' : 'Wszystkie zadania zakończone.');
        // Błędy aplikacji z ostatniej doby (dziennik w Administracji): strony, widżet i zadania zakończone wyjątkiem.
        if (isset($out['app_errors'])) {
            $a = (array) $out['app_errors'];
            $n = (int) ($a['events'] ?? 0);
            $top = is_array($a['top'] ?? null) ? $a['top'] : null;
            match (true) {
                isset($a['error']) => $set('app', 'warn', '-', 'Dziennik błędów niedostępny: ' . truncate((string) $a['error'], 120)),
                $n === 0 => $set('app', 'ok', 'bez błędów', 'W ostatniej dobie panel nie zapisał żadnego błędu.'),
                default => $set('app', $n >= self::APP_ERRORS_BAD ? 'bad' : 'warn', $cnt($n, 'błąd', 'błędy', 'błędów'),
                    'W ostatniej dobie: ' . $cnt((int) ($a['kinds'] ?? 0), 'rodzaj', 'rodzaje', 'rodzajów') . '.'
                    . ($top ? ' Najczęstszy: ' . truncate((string) $top['message'], 140) . ($top['place'] ? ' (' . $top['place'] . ')' : '') . ', ' . $cnt((int) $top['hits'], 'raz', 'razy', 'razy') . '.' : '')
                    . ' Lista w części „Błędy aplikacji” niżej.'),
            };
        }
        return $c;
    }

    /**
     * Zapis przebiegu i e-mail do administratorów przy zmianie stanu na „nie działa” albo z powrotem na „działa”.
     * @return array{checks: array, alerted: int}
     */
    public static function record(array $out, ?string $today = null): array
    {
        $db = Db::get();
        $checks = self::evaluate($out, $today);
        $prevRow = $db->one('SELECT checks_json FROM health_runs ORDER BY id DESC LIMIT 1');
        $prev = $prevRow ? json_in($prevRow['checks_json']) : [];
        $db->insert('health_runs', ['checks_json' => json_out($checks), 'created_at' => now_utc()]);
        $db->run('DELETE FROM health_runs WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400)]);
        $down = [];
        $up = [];
        foreach ($checks as $k => $c) {
            $was = (string) ($prev[$k]['status'] ?? '');
            if ($c['status'] === 'bad' && $was !== 'bad') {
                $down[] = '- ' . self::NAMES[$k] . ': ' . $c['detail'] . ' (' . $c['value'] . ')';
            } elseif ($was === 'bad' && $c['status'] === 'ok') {
                $up[] = '- ' . self::NAMES[$k] . ': znów działa (' . $c['value'] . ').';
            }
        }
        $alerted = 0;
        if (($down || $up) && Mailer::enabled()) {
            // Na start panel działa pod adresem od Render (bez APP_URL), więc bierzemy adres z konfiguracji tak jak wszędzie.
            $url = Config::appUrl() . '/administracja#zrodla';
            $subject = $down ? 'Panel: ' . count($down) . ' ' . plural(count($down), 'źródło danych nie działa', 'źródła danych nie działają', 'źródeł danych nie działa') : 'Panel: źródła danych znów działają';
            $text = "Dzień dobry,\n\nzadanie dzienne panelu " . Config::get('APP_NAME') . " sprawdziło źródła danych.\n\n"
                . ($down ? "Nie działa:\n" . implode("\n", $down) . "\n\n" : '') . ($up ? "Wróciło:\n" . implode("\n", $up) . "\n\n" : '')
                . "Szczegóły i historia: " . $url . "\n\nTo powiadomienie przychodzi tylko przy zmianie stanu.";
            foreach (array_filter(array_map(static fn (string $e): string => mb_strtolower(trim($e)), explode(',', (string) Config::get('ADMIN_EMAILS')))) as $to) {
                $alerted += Mailer::send($to, $subject, $text, null, 'health')['ok'] ? 1 : 0;
            }
        }
        return ['checks' => $checks, 'alerted' => $alerted];
    }

    /**
     * Ostatni stan i historia do ekranu administracji.
     * @return array{latest: ?array, at: ?string, lastOk: array<string, ?string>, history: array<int, array{at: string, checks: array}>}
     */
    public static function overview(int $days = 14): array
    {
        $rows = Db::get()->all('SELECT checks_json, created_at FROM health_runs ORDER BY id DESC LIMIT 60');
        $lastOk = [];
        foreach (array_keys(self::NAMES) as $k) {
            $lastOk[$k] = null;
            foreach ($rows as $r) {
                if ((json_in($r['checks_json'])[$k]['status'] ?? '') === 'ok') {
                    $lastOk[$k] = (string) $r['created_at'];
                    break;
                }
            }
        }
        return [
            'latest' => $rows ? json_in($rows[0]['checks_json']) : null,
            'at' => $rows ? (string) $rows[0]['created_at'] : null,
            'lastOk' => $lastOk,
            'history' => array_map(static fn (array $r): array => ['at' => (string) $r['created_at'], 'checks' => json_in($r['checks_json'])], array_slice($rows, 0, $days)),
        ];
    }
}
